<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Member;
use App\Models\MemberWallet;
use App\Models\SocialPost;
use App\Models\SocialPostComment;
use App\Support\Translatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Community (Phase 5a) — HQ announcement feed for the app, with app-user engagement.
 * Members see 'public' + 'members' posts; retail customers see 'public' only. Likes
 * and comments come from the signed-in identity (Member or Customer) via polymorphic
 * tables, so no admin User login is needed.
 */
class CommunityController extends Controller
{
    /** GET /community/feed — visible posts, pinned first then newest. */
    public function feed(Request $request): JsonResponse
    {
        $posts = $this->visible($request)
            ->with(['author', 'poster', 'media'])
            ->withCount(['reactions', 'appComments'])
            ->orderByDesc('pinned')
            ->orderByDesc('created_at')
            ->paginate(15)
            ->through(fn (SocialPost $p) => $this->present($p, $request));

        return response()->json($posts);
    }

    /** POST /community/posts — a member shares a post to the team feed. */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        // The community feed is the closed members' space; retail customers can read but not post.
        abort_unless($user instanceof Member, 403, 'Only members can post to the community.');

        $data = $request->validate([
            'title' => ['nullable', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:4000'],
            'visibility' => ['nullable', 'in:public,members'],
            'photo' => ['nullable', 'image', 'max:8192'],   // item 8: post with picture
        ]);

        $post = SocialPost::create([
            'poster_type' => $user->getMorphClass(),
            'poster_id' => $user->getKey(),
            'title' => $data['title'] ?? null,
            'body' => $data['body'],
            'visibility' => $data['visibility'] ?? 'members',
        ]);

        if ($request->hasFile('photo')) {
            $post->media()->create([
                'path' => $request->file('photo')->store('community', 'public'),
                'type' => 'image',
            ]);
        }

        return response()->json(['data' => $this->present($post->load(['poster', 'media']), $request)], 201);
    }

    /** DELETE /community/posts/{post} — a member removes their own post. */
    public function destroy(Request $request, SocialPost $post): JsonResponse
    {
        abort_unless($this->ownedBy($request, $post), 404);
        $post->delete();

        return response()->json(['ok' => true]);
    }

    /** GET /community/posts/{post} — a single post. */
    public function show(Request $request, SocialPost $post): JsonResponse
    {
        abort_unless($this->canSee($request, $post), 404);
        $post->loadCount(['reactions', 'appComments'])->load(['author', 'poster']);

        return response()->json(['data' => $this->present($post, $request)]);
    }

    /** POST /community/posts/{post}/like — toggle the signed-in user's like. */
    public function toggleLike(Request $request, SocialPost $post): JsonResponse
    {
        abort_unless($this->canSee($request, $post), 404);
        $user = $request->user();

        $existing = $post->reactions()
            ->where('reactor_type', $user->getMorphClass())
            ->where('reactor_id', $user->getKey())
            ->first();

        if ($existing) {
            $existing->delete();
            $liked = false;
        } else {
            $post->reactions()->create([
                'reactor_type' => $user->getMorphClass(),
                'reactor_id' => $user->getKey(),
                'type' => 'like',
            ]);
            $liked = true;
        }

        return response()->json(['liked' => $liked, 'like_count' => $post->reactions()->count()]);
    }

    /** GET /community/posts/{post}/comments — comments, oldest first. */
    public function comments(Request $request, SocialPost $post): JsonResponse
    {
        abort_unless($this->canSee($request, $post), 404);

        $comments = $post->appComments()->where('is_hidden', false)->with('author')->orderBy('created_at')
            ->paginate(30)
            ->through(fn (SocialPostComment $c) => $this->presentComment($c));

        return response()->json($comments);
    }

    /** POST /community/posts/{post}/comments — add a comment. */
    public function addComment(Request $request, SocialPost $post): JsonResponse
    {
        abort_unless($this->canSee($request, $post), 404);
        $data = $request->validate(['body' => ['required', 'string', 'max:2000']]);
        $user = $request->user();

        $comment = $post->appComments()->create([
            'author_type' => $user->getMorphClass(),
            'author_id' => $user->getKey(),
            'body' => $data['body'],
        ]);

        return response()->json(['data' => $this->presentComment($comment->load('author'))], 201);
    }

    /**
     * GET /community/leaderboard?metric=bv|gbv|team|earnings — top members for a
     * metric, plus the caller's own standing (even if outside the top list).
     * Member-only — leaderboards rank the MLM network.
     */
    public function leaderboard(Request $request): JsonResponse
    {
        $me = $request->user();
        abort_unless($me instanceof Member, 403, 'Leaderboards are for members.');

        $metric = in_array($request->query('metric'), ['bv', 'gbv', 'team', 'earnings'], true)
            ? $request->query('metric') : 'bv';

        // Rank expression per metric (earnings needs the wallet join). Use the bare
        // column — it carries numeric affinity so comparisons sort numerically; wrapping
        // it (COALESCE/arithmetic) drops affinity and makes sqlite compare it as text.
        $valueExpr = match ($metric) {
            'gbv' => 'members.gbv',
            'team' => 'members.downline_count',
            'earnings' => 'mw.earning_total',
            default => 'members.bv',
        };

        $base = fn () => Member::query()
            ->where('members.status', 'active')
            ->when($metric === 'earnings', fn ($q) => $q->leftJoin('member_wallets as mw', 'mw.member_id', '=', 'members.id'));

        $top = $base()
            ->with('rank')
            ->select('members.*')
            ->selectRaw("$valueExpr as metric_value")
            ->orderByDesc('metric_value')
            ->orderBy('members.id')
            ->limit(20)
            ->get()
            ->values()
            ->map(fn (Member $m, int $i) => $this->presentRank($m, $i + 1, $me, (float) $m->metric_value, $metric));

        // The caller's value + global rank (1 + how many active members rank above them).
        $myValue = $this->metricValue($me, $metric);
        $myRank = $base()->whereRaw("$valueExpr > ?", [$myValue])->count() + 1;

        return response()->json([
            'metric' => $metric,
            'me' => [
                'rank' => $myRank,
                'value' => $myValue,
                'member_code' => $me->member_code,
                'name' => $me->name,
            ],
            'top' => $top,
        ]);
    }

    /**
     * GET /community/champions — the champion list BY RANK for the Info screen
     * (item 19, board 2026-08-12): every active rank from Corporate Director down,
     * with its top active members by BV. Open to members AND customers — it is a
     * motivational showcase, not network data.
     */
    public function champions(): JsonResponse
    {
        $ranks = \App\Models\Rank::where('is_active', true)
            ->where('depth', '>', 0)                 // MEMBER (depth 0) is not a "champion" tier
            ->orderByDesc('depth')
            ->get()
            ->map(fn (\App\Models\Rank $rank) => [
                'rank' => \App\Support\Translatable::pick($rank->name) ?: $rank->code,
                'depth' => (int) $rank->depth,
                'members' => Member::where('status', 'active')
                    ->where('rank_id', $rank->id)
                    ->orderByDesc('bv')
                    ->orderBy('id')
                    ->limit(5)
                    ->get()
                    ->map(fn (Member $m) => [
                        'member_code' => $m->member_code,
                        'name' => $m->name,
                        'city' => $m->city,
                        'bv' => (float) $m->bv,
                    ])->values(),
            ])
            ->filter(fn (array $tier) => $tier['members']->isNotEmpty())
            ->values();

        return response()->json(['data' => $ranks]);
    }

    protected function metricValue(Member $m, string $metric): float
    {
        return match ($metric) {
            'gbv' => (float) $m->gbv,
            'team' => (float) $m->downline_count,
            'earnings' => (float) (MemberWallet::where('member_id', $m->id)->value('earning_total') ?? 0),
            default => (float) $m->bv,
        };
    }

    protected function presentRank(Member $m, int $rank, Member $me, float $value, string $metric = 'bv'): array
    {
        $mine = (int) $m->id === (int) $me->id;

        return [
            'rank' => $rank,
            'member_code' => $m->member_code,
            'name' => $m->name,
            // Every row carries a TBP title so the ranking column is never empty;
            // `titled` marks real stage-holders (depth ≥ 1) for the gold treatment.
            'tier' => Translatable::pick($m->rank?->name) ?: 'Distributor',
            'titled' => (bool) ($m->rank && (int) $m->rank->depth > 0),
            // Income is private — on the earnings board others see the ORDER, not
            // the amount; only your own row keeps its number.
            // Board 2026-12-02: the business value of others is masked too ("12,xx,xxx").
            'value' => (in_array($metric, ['earnings', 'bv', 'gbv'], true) && ! $mine) ? null : round($value, 2),
            'masked' => in_array($metric, ['bv', 'gbv'], true) ? self::maskAmount($value) : null,
            'mine' => $mine,
        ];
    }

    /** 1234567 → "12,xx,xxx": the size of a figure without the figure. */
    public static function maskAmount(float $value): string
    {
        $text = \App\Support\Money::group(floor(abs($value)), 0);
        $seen = 0;

        return (string) preg_replace_callback('/\d/', function ($m) use (&$seen) {
            return ++$seen <= 2 ? $m[0] : 'x';
        }, $text);
    }

    /**
     * GET /community/promotions?period=recent|month|all — "Company Promoted Distributors"
     * (board 2026-12-02): who was promoted, from which stage to which, and when. `recent` = the
     * last 30 days, `month` = this calendar month, `all` = every stage holder by the date the
     * current stage was reached (newest first). No business value is sent. Open to members and
     * customers alike — a showcase, like the champions list.
     */
    public const PROMOTED_LIMIT = 50;

    /** "Company Promoted" on the home screen: these stages, the highest first (board 2026-12-04). */
    public const PROMOTED_CATEGORIES = ['CORPORATE_DIRECTOR' => 'Corporate', 'STATE_DIRECTOR' => 'State', 'ZONAL_DIRECTOR' => 'Zonal', 'DISTRICT_DIRECTOR' => 'District'];

    /** How many of one category the home row carries. */
    public const PROMOTED_PER_CATEGORY = 50;

    public const TOP_DEALERS = 20;

    /** Never in "Dealers Based on Monthly Score": Head Office, Area Distributor, Sub Dealer, Retailer. */
    public const NOT_TOP_DEALER_LEVELS = ['hq', 'area_dealer', 'sub_dealer', 'reseller'];

    /**
     * "Company Promoted" (management 2026-12-04): the holders of Corporate, State, Zonal and
     * District, in that order; within a category the EARLIER holders first, then the newer ones,
     * by the date the stage was reached (a holder from before the register has no date and
     * leads). No business value is sent.
     */
    protected function promotedHolders(): \Illuminate\Support\Collection
    {
        $ranks = \App\Models\Rank::whereIn('code', array_keys(self::PROMOTED_CATEGORIES))->get()->keyBy('code');
        $label = fn (\App\Models\Rank $r) => Translatable::pick($r->name) ?: $r->code;
        $out = collect();

        foreach (self::PROMOTED_CATEGORIES as $code => $category) {
            if (! $rank = $ranks->get($code)) {
                continue;
            }
            $holders = Member::query()->where('members.status', 'active')->where('members.rank_id', $rank->id)
                ->select('members.*')
                ->selectSub(\App\Models\RankChange::query()->selectRaw('MAX(changed_at)')->whereColumn('member_id', 'members.id')
                    ->where('direction', 'up')->where('to_rank_id', $rank->id), 'stage_reached_at')
                ->orderByRaw('stage_reached_at is not null')->orderBy('stage_reached_at')->orderBy('members.id')
                ->limit(self::PROMOTED_PER_CATEGORY)->get();

            foreach ($holders as $m) {
                $out->push([
                    'member_code' => $m->member_code,
                    'name' => $m->name,
                    'city' => $m->city,
                    'photo_url' => \App\Http\Resources\ProductResource::imageUrl($m->photo_path),
                    'from_rank' => null,
                    'to_rank' => $label($rank),
                    'depth' => (int) $rank->depth,
                    'achieved_on' => $m->stage_reached_at ? \Illuminate\Support\Carbon::parse($m->stage_reached_at)->toDateString() : null,
                    'category' => $category,
                ]);
            }
        }

        return $out;
    }

    /**
     * GET /community/top-dealers — "Dealers Based on Monthly Score" (management 2026-12-04): the
     * 20 DEALERS that billed the most this month — the order of admin → Report → Branch Scorecard.
     * Head Office is never shown, nor an Area Distributor, Sub Dealer or Retailer (user, the same day). While the new month has no bill yet, last month's order
     * stands. Who they are and how to reach them; never an amount.
     */
    public function topDealers(): JsonResponse
    {
        $rank = function (\Illuminate\Support\Carbon $month) {
            return \App\Models\Branch::query()->where('branches.is_active', true)
                ->whereNotIn('branches.level', self::NOT_TOP_DEALER_LEVELS)
                ->select('branches.*')
                ->selectRaw("(select coalesce(sum(s.grand_total), 0) from sales_invoices s where s.branch_id = branches.id and s.date between ? and ?
                    and s.cancelled_at is null and (s.status is null or s.status <> 'cancelled')) as sales_value",
                    [$month->copy()->startOfMonth()->toDateString(), $month->copy()->endOfMonth()->toDateString()])
                // only a dealer with a bill in the month
                ->whereRaw("exists (select 1 from sales_invoices s where s.branch_id = branches.id and s.date between ? and ? and s.grand_total > 0
                    and s.cancelled_at is null and (s.status is null or s.status <> 'cancelled'))",
                    [$month->copy()->startOfMonth()->toDateString(), $month->copy()->endOfMonth()->toDateString()])
                ->orderByDesc('sales_value')->orderBy('branches.id')
                ->limit(self::TOP_DEALERS)->with('distributorUser')->get();
        };
        $month = now()->startOfMonth();
        $branches = $rank($month);
        if ($branches->isEmpty()) {
            $month = now()->subMonthNoOverflow()->startOfMonth();
            $branches = $rank($month);
        }

        // the person in charge = the dealership's own login; their photo is the distributor's
        $codes = $branches->map(fn ($b) => $b->distributorUser?->member_code)->filter()->unique()->values();
        $photos = $codes->isEmpty() ? collect() : Member::whereIn('member_code', $codes)->pluck('photo_path', 'member_code');

        return response()->json([
            'month' => $month->format('Y-m'),
            'data' => $branches->values()->map(fn (\App\Models\Branch $b, int $i) => [
                'id' => $b->id,
                'position' => $i + 1,
                'name' => $b->name,
                'city' => $b->city,
                'level' => ucfirst(str_replace('_', ' ', (string) $b->level)),
                'incharge' => $b->incharge ?: $b->distributorUser?->name,
                'photo_url' => \App\Http\Resources\ProductResource::imageUrl($photos[$b->distributorUser?->member_code] ?? null),
                'map_id' => $b->distributorUser?->member_code,
                'address' => $b->address,
                'pincode' => $b->pincode,
                'phone' => $b->distributorUser?->phone ?: $b->phone,
            ]),
        ]);
    }

    public function promotions(Request $request): JsonResponse
    {
        $period = in_array($request->query('period'), ['recent', 'month', 'all', 'holders'], true) ? $request->query('period') : 'recent';

        // Management 2026-12-04: the home's "Company Promoted" row lists the holders by category.
        // A build up to 3.11.17 asks for that row as `recent`, so it gets the new list at once,
        // without an update; later builds ask for `holders` and keep `recent` = the last 30 days.
        $sent = trim((string) $request->header('X-App-Version'));
        $oldBuild = ! preg_match('/^\d+(\.\d+){1,3}$/', $sent) || version_compare($sent, '3.11.18', '<');
        if ($period === 'holders' || ($period === 'recent' && $oldBuild)) {
            return response()->json(['period' => $period, 'data' => $this->promotedHolders()->values()]);
        }
        $since = match ($period) {
            'recent' => now()->subDays(30)->startOfDay(),
            'month' => now()->startOfMonth(),
            default => null,
        };

        $rows = \App\Models\RankChange::query()
            ->where('direction', 'up')
            ->when($since, fn ($q) => $q->where('changed_at', '>=', $since))
            // "all" lists holders of a stage: only the promotion into the stage still held
            ->when($period === 'all', fn ($q) => $q->whereIn('id', \App\Models\RankChange::query()
                ->selectRaw('MAX(rank_changes.id)')
                ->join('members', fn ($j) => $j->on('members.id', '=', 'rank_changes.member_id')->on('members.rank_id', '=', 'rank_changes.to_rank_id'))
                ->groupBy('rank_changes.member_id')))
            ->whereHas('member', fn ($q) => $q->where('status', 'active'))
            ->with(['member', 'fromRank', 'toRank'])
            ->orderByDesc('changed_at')->orderByDesc('id')
            ->limit($period === 'all' ? 200 : 3000)
            ->get()
            // one card a distributor: their latest promotion of the period
            ->unique('member_id')->values();

        // Board 2026-12-04: the home lists ("recent", "month") run by HIERARCHY — the highest
        // stage first, down to the lowest, the newest first within a stage — and show 50.
        // ("all", the board's Promotion tab, stays by date.)
        if ($period !== 'all') {
            $rows = $rows->sort(fn (\App\Models\RankChange $a, \App\Models\RankChange $b) => [(int) ($b->toRank?->depth ?? 0), $b->changed_at?->timestamp ?? 0, $b->id]
                <=> [(int) ($a->toRank?->depth ?? 0), $a->changed_at?->timestamp ?? 0, $a->id])
                ->take(self::PROMOTED_LIMIT)->values();
        }

        $label = fn (?\App\Models\Rank $r) => $r ? (Translatable::pick($r->name) ?: $r->code) : null;

        return response()->json([
            'period' => $period,
            'data' => $rows->map(fn (\App\Models\RankChange $c) => [
                'member_code' => $c->member->member_code,
                'name' => $c->member->name,
                'city' => $c->member->city,
                'photo_url' => \App\Http\Resources\ProductResource::imageUrl($c->member->photo_path),
                'from_rank' => $label($c->fromRank),
                'to_rank' => $label($c->toRank),
                'depth' => (int) ($c->toRank?->depth ?? 0),
                'achieved_on' => optional($c->changed_at)->toDateString(),
            ]),
        ]);
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /** Base query of posts the signed-in identity may see. */
    protected function visible(Request $request)
    {
        $levels = $request->user() instanceof Member ? ['public', 'members'] : ['public'];

        // Hidden = moderated away by admin (item 8) — invisible in the app, kept in DB.
        return SocialPost::published()->whereIn('visibility', $levels)->where('is_hidden', false);
    }

    protected function canSee(Request $request, SocialPost $post): bool
    {
        $levels = $request->user() instanceof Member ? ['public', 'members'] : ['public'];

        return in_array($post->visibility, $levels, true)
            && ! $post->is_hidden
            && ($post->published_at === null || $post->published_at->lte(now()));
    }

    /** A post the signed-in identity authored (member team-feed post). */
    protected function ownedBy(Request $request, SocialPost $post): bool
    {
        $user = $request->user();

        return $post->poster_type === $user->getMorphClass()
            && (int) $post->poster_id === (int) $user->getKey();
    }

    protected function present(SocialPost $post, Request $request): array
    {
        $user = $request->user();
        $isMemberPost = $post->poster_id !== null;

        return [
            'id' => $post->id,
            'title' => $post->title,
            'body' => $post->body,
            'pinned' => (bool) $post->pinned,
            // Member posts show the member's name; HQ announcements show the brand.
            'author' => $isMemberPost ? ($post->poster?->name ?: 'Member') : ($post->author?->name ?: 'Lord ICL'),
            'kind' => $isMemberPost ? 'member' : 'announcement',
            'mine' => $this->ownedBy($request, $post),
            'visibility' => $post->visibility,
            // Post pictures (item 8) — request-host URLs so LAN phones resolve them.
            'images' => $post->media->where('type', 'image')->sortBy('sort')
                ->map(fn ($m) => media_url($m->path))->filter()->values(),
            'like_count' => (int) ($post->reactions_count ?? $post->reactions()->count()),
            'comment_count' => (int) ($post->app_comments_count ?? $post->appComments()->count()),
            'liked' => $post->reactions()
                ->where('reactor_type', $user->getMorphClass())
                ->where('reactor_id', $user->getKey())
                ->exists(),
            'created_at' => optional($post->created_at)->toIso8601String(),
        ];
    }

    protected function presentComment(SocialPostComment $c): array
    {
        return [
            'id' => $c->id,
            'author' => $c->author?->name ?: 'Member',
            'body' => $c->body,
            'created_at' => optional($c->created_at)->toIso8601String(),
        ];
    }
}
