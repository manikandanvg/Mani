<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * L-BOX device API: make every reply readable by the SIM7600's own HTTP stack.
 *
 * An L-BOX Pro on 4G does not go through the ESP32's HTTP client — the modem
 * makes the request itself, and that stack has two limits:
 *
 *   - It sends no Accept header. An unknown token then got the browser answer
 *     (302 to the admin login) instead of a 401, so the box never showed
 *     "Not paired here" — it only logged a silent `beat ok=0`.
 *   - It cannot follow a chunked reply: it reports length 0 and the box reads an
 *     empty body. PHP sets no Content-Length on a JSON response, so Apache sends
 *     it chunked. On 2026-11-28 that cost a pairing: the server answered 201 and
 *     burned the code, the box received nothing and kept no token.
 *
 * So: treat every device request as JSON, and put an explicit Content-Length on
 * every buffered reply. Streamed / file replies set their own (OTA, voice WAVs).
 */
class DeviceApiResponse
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->is('api/device/*')) {
            return $next($request);
        }
        $request->headers->set('Accept', 'application/json');

        $response = $next($request);

        if ($response instanceof StreamedResponse || $response instanceof BinaryFileResponse) {
            return $response;
        }
        $content = $response->getContent();
        if ($content !== false && ! $response->headers->has('Content-Length') && ! $response->headers->has('Transfer-Encoding')) {
            $response->headers->set('Content-Length', (string) strlen($content));
        }

        return $response;
    }
}
