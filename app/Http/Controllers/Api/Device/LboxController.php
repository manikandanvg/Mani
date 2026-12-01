<?php

namespace App\Http\Controllers\Api\Device;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\Firmware;
use App\Models\VoiceAnnouncement;
use App\Services\Lbox\AnnouncementService;
use App\Services\Lbox\DeviceAttendanceService;
use App\Services\Lbox\DeviceService;
use App\Services\Phone\MissedCallVerification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * L-BOX device API (/api/device/v1). The box authenticates with the Sanctum token it
 * received when its one-time pairing code was redeemed at first boot. Endpoints match
 * the LBOX OS firmware contract: register, heartbeat, attendance tap, voice queue, OTA.
 */
class LboxController extends Controller
{
    public function __construct(
        protected DeviceService $devices,
        protected AnnouncementService $announcements,
    ) {
    }

    /** POST register — public; auth = serial + one-time pairing code. */
    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'serial_no' => ['required', 'string', 'max:40'],
            'pairing_code' => ['required', 'string', 'max:16'],
            'board_type' => ['nullable', 'in:lite,pro,standard'],
            'firmware_version' => ['nullable', 'string', 'max:24'],
            'mac' => ['nullable', 'string', 'max:17'],
        ]);

        try {
            [$device, $token] = $this->devices->register($data['serial_no'], $data['pairing_code'], $data);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'ok' => true,
            'token' => $token,
            'device' => [
                'uuid' => $device->uuid,
                'name' => $device->name,
                'branch' => $device->branch?->name,
            ],
        ], 201);
    }

    /** POST heartbeat — telemetry in; pending work counts out. */
    public function heartbeat(Request $request): JsonResponse
    {
        $device = $this->device($request);

        $data = $request->validate([
            'firmware_version' => ['nullable', 'string', 'max:24'],
            'battery_pct' => ['nullable', 'integer', 'between:0,100'],
            'rssi' => ['nullable', 'integer', 'between:-150,0'],
            'uptime_s' => ['nullable', 'integer', 'min:0'],
            'lat' => ['nullable', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'numeric', 'between:-180,180'],
        ]);

        $this->devices->heartbeat($device, $data + ['ip' => $request->ip()]);

        $latest = Firmware::where('board_type', $device->board_type)->where('is_active', true)->first();

        return response()->json([
            'ok' => true,
            'pending_announcements' => $device->announcements()->where('status', 'pending')->count(),
            'ota_available' => $latest !== null
                && version_compare($latest->version, (string) $device->firmware_version, '>'),
            // HQ speaker volume: the box applies it when volume_ver changes (0 = never set)
            'volume' => $device->volume_level,
            'volume_ver' => $device->volume_updated_at?->getTimestamp() ?? 0,
            // Fleet relocation (LBOX_DEVICE_API_URL): a box provisioned against the
            // LAN re-points itself here and reboots — no site visit. Only ever sent
            // when HQ sets it explicitly; an unset value must never move a fleet.
            // Boxes older than fw 1.0.12 ignore the key AND cannot do TLS, so never
            // publish an https base until every box has taken that update.
            'api_url' => config('lbox.device_api_url') ?: null,
            // Wi-Fi pushed from the app / Devices page (install flow 2026-09-05): a Pro
            // online over 4G joins the branch router without a site visit; a box whose
            // router changed picks the new one up as soon as it can reach us at all.
            'wifi' => $device->wifiPayload(),
        ]);
    }

    /** POST attendance — RFID tap. The box speaks/displays the returned message. */
    public function attendance(Request $request, DeviceAttendanceService $taps): JsonResponse
    {
        $device = $this->device($request);

        $data = $request->validate([
            'tag_uid' => ['required', 'string', 'max:32'],
        ]);

        $result = $taps->tap($device, $data['tag_uid']);

        // Spoken form of the result (cached per line — "Welcome X" renders once).
        $audio = app(\App\Services\Lbox\VoiceRenderService::class)
            ->render($result['message'], $device->language ?? 'en');

        return response()->json(['ok' => true, 'audio_url' => $this->audioUrl($audio)] + $result);
    }

    /** GET announcements — oldest pending lines (marked delivered). Poll every few seconds. */
    public function announcements(Request $request): JsonResponse
    {
        $device = $this->device($request);

        $lines = $this->announcements->pull($device);

        return response()->json([
            'data' => $lines->map(fn (VoiceAnnouncement $a) => [
                'id' => $a->id,
                'type' => $a->type,
                'message' => $a->message,
                'payload' => $a->payload,
                'audio_url' => $this->audioUrl($a->audio_path),
            ])->values(),
        ]);
    }

    /** POST announcements/ack — after speaking. */
    public function ackAnnouncements(Request $request): JsonResponse
    {
        $device = $this->device($request);

        $data = $request->validate([
            'ids' => ['required', 'array'],
            'ids.*' => ['integer'],
        ]);

        return response()->json(['ok' => true, 'acked' => $this->announcements->ack($device, $data['ids'])]);
    }

    /** POST ai/ask — {text}. Tier-1 intent answers from live business data. */
    public function aiAsk(Request $request, \App\Services\Lbox\AssistantService $assistant): JsonResponse
    {
        $device = $this->device($request);

        $data = $request->validate(['text' => ['required', 'string', 'max:500']]);

        $reply = $assistant->ask($device, $data['text']);

        return response()->json([
            'ok' => true,
            'intent' => $reply['intent'],
            'answer' => $reply['answer'],
            'action' => $reply['action'] ?? null,
            'audio_url' => $this->audioUrl($reply['audio_path']),
        ]);
    }

    /**
     * POST phone-signal — {type: call|sms, from, text?}. A member reached the box's SIM: a missed
     * call (the box cut it unanswered) or an SMS. Stored in phone_signals whatever the outcome;
     * verifies the pending number verification for that sender when there is one.
     */
    public function phoneSignal(Request $request, MissedCallVerification $verify): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', 'in:call,sms'],
            'from' => ['required', 'string', 'max:40'],
            'text' => ['nullable', 'string', 'max:2000'],
        ]);
        /** @var Device $device */
        $device = $request->user();
        $signal = $verify->signal($device, $data['type'], $data['from'], $data['text'] ?? null);

        return response()->json(['ok' => true, 'id' => $signal->id, 'result' => $signal->result], 201);
    }

    /**
     * POST phone-signals — {items: [{type, from, text?, sent_at?}]}. The same as phone-signal for
     * a whole batch: the box reports its queued missed calls and every stored SMS in one request
     * (over 4G each request is its own TLS session, and a rush of texts must clear in seconds).
     * sent_at is the network's timestamp on an SMS; a text delivered late is judged by it.
     */
    public function phoneSignals(Request $request, MissedCallVerification $verify): JsonResponse
    {
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:60'],
            'items.*.type' => ['required', 'in:call,sms'],
            'items.*.from' => ['required', 'string', 'max:40'],
            'items.*.text' => ['nullable', 'string', 'max:2000'],
            'items.*.sent_at' => ['nullable', 'string', 'max:30'],
        ]);
        /** @var Device $device */
        $device = $request->user();
        $results = [];
        foreach ($data['items'] as $item) {
            $results[] = $verify->signal($device, $item['type'], $item['from'], $item['text'] ?? null, $item['sent_at'] ?? null)->result;
        }

        return response()->json([
            'ok' => true,
            'stored' => count($results),
            'verified' => count(array_keys($results, \App\Models\PhoneSignal::RESULT_VERIFIED, true)),
        ], 201);
    }

    /** POST ai/voice — multipart {audio: wav}. Whisper transcribes, then Tier-1 answers. */
    public function aiVoice(
        Request $request,
        \App\Services\Lbox\SttService $stt,
        \App\Services\Lbox\AssistantService $assistant,
    ): JsonResponse {
        $device = $this->device($request);

        $request->validate(['audio' => ['required', 'file', 'max:10240']]);

        $path = $request->file('audio')->store('lbox-stt-inbox');
        $hint = $device->language ?? null;
        $transcript = $stt->transcribe(Storage::path($path), $hint);

        if (! $transcript) {
            Storage::delete($path);
            \Illuminate\Support\Facades\Log::info("[lbox-voice] {$device->serial_no}: nothing understood (hint " . ($hint ?: 'auto') . ')');

            return response()->json(['message' => 'Could not understand the audio.'], 422);
        }

        $reply = $assistant->ask($device, $transcript);

        // A Tamil-language box hears an English question as Tamil letters and nothing
        // matches. If the first pass found no intent, listen once more in English.
        if ($reply['intent'] === 'fallback' && $hint && $hint !== 'en') {
            $alt = $stt->transcribe(Storage::path($path), 'en');
            if ($alt && $alt !== $transcript) {
                $second = $assistant->ask($device, $alt);
                if ($second['intent'] !== 'fallback') {
                    [$transcript, $reply] = [$alt, $second];
                }
            }
        }
        Storage::delete($path);
        \Illuminate\Support\Facades\Log::info("[lbox-voice] {$device->serial_no}: heard '{$transcript}' -> {$reply['intent']}");

        return response()->json([
            'ok' => true,
            'transcript' => $transcript,
            'intent' => $reply['intent'],
            'answer' => $reply['answer'],
            'action' => $reply['action'] ?? null,
            'audio_url' => $this->audioUrl($reply['audio_path']),
        ]);
    }

    /** GET ota/check — newer active firmware for this board, if any. */
    public function otaCheck(Request $request): JsonResponse
    {
        $device = $this->device($request);

        $latest = Firmware::where('board_type', $device->board_type)->where('is_active', true)->first();

        if (! $latest || ! version_compare($latest->version, (string) $device->firmware_version, '>')) {
            return response()->json(['update' => null]);
        }

        return response()->json([
            'update' => [
                'version' => $latest->version,
                'sha256' => $latest->sha256,
                'size_bytes' => (int) $latest->size_bytes,
                'url' => url("/api/device/v1/ota/download/{$latest->id}"),
            ],
        ]);
    }

    /** GET ota/download/{firmware} — stream the binary (board must match). */
    public function otaDownload(Request $request, int $firmware)
    {
        $device = $this->device($request);

        $fw = Firmware::where('id', $firmware)->where('board_type', $device->board_type)->firstOrFail();

        abort_unless(Storage::disk('local')->exists($fw->path), 404, 'Firmware binary missing.');

        // Explicit Content-Length: download() is a StreamedResponse with no
        // length, so Apache chunks it, and the Pro's SIM7600 HTTP stack cannot
        // follow chunked replies — it reported a fragment's size, the box began
        // an Update of that size and failed (live, pro 1.3.10, 2026-09-21).
        return Storage::disk('local')->download($fw->path, "lbox-{$fw->board_type}-{$fw->version}.bin", [
            'Content-Length' => (string) Storage::disk('local')->size($fw->path),
        ]);
    }

    /**
     * Absolute URL for a rendered voice WAV on the public disk (null-safe).
     * Built from THIS request's host+base, not APP_URL: the boxes call the API
     * by LAN IP (e.g. 192.168.1.2/lordicl-next/public) while APP_URL is a
     * dev-only hostname (lordicl.test) the ESP32 cannot resolve — a WAV link
     * on that host downloads nothing and the box stays silent.
     */
    protected function audioUrl(?string $path): ?string
    {
        return $path ? url('storage/' . ltrim($path, '/')) : null;
    }

    /** Resolve the authenticated Device, or 403 (member/customer tokens don't belong here). */
    protected function device(Request $request): Device
    {
        $device = $request->user();
        abort_unless($device instanceof Device, 403, 'Device token required.');
        abort_if($device->status !== 'active', 403, 'Device is ' . $device->status . '.');

        return $device;
    }
}
