<?php

namespace App\Livewire;

use App\Filament\Resources\SocialPostResource;
use App\Models\SocialPost;
use App\Models\SocialPostComment;
use Livewire\Component;

/**
 * Who liked a community post and what was commented on it (board 2026-12-15) — the popup on the
 * Community Posts list. Head Office hides or deletes a comment right there.
 */
class SocialPostEngagement extends Component
{
    public int $postId;

    /** Rows shown of each list at first; "Show more" adds as many again. */
    public const STEP = 50;

    public int $likesShown = self::STEP;

    public int $commentsShown = self::STEP;

    public function mount(int $postId): void
    {
        $this->postId = $postId;
        $this->post();
    }

    protected function post(): SocialPost
    {
        abort_unless(SocialPostResource::canViewAny(), 403);

        return SocialPost::findOrFail($this->postId);
    }

    protected function comment(int $id): SocialPostComment
    {
        return $this->post()->appComments()->findOrFail($id);
    }

    public function toggleComment(int $id): void
    {
        $comment = $this->comment($id);
        $comment->update(['is_hidden' => ! $comment->is_hidden]);
    }

    public function deleteComment(int $id): void
    {
        $this->comment($id)->delete();
    }

    public function more(string $list): void
    {
        $list === 'likes' ? $this->likesShown += self::STEP : $this->commentsShown += self::STEP;
    }

    /** "LJT01 — Name" of an app user: a distributor, or a shop customer (no member code). */
    public static function who($person): string
    {
        return $person ? trim(($person->member_code ?? '') . ' — ' . $person->name, ' —') : '—';
    }

    public function render()
    {
        $post = $this->post();

        return view('livewire.social-post-engagement', [
            'post' => $post,
            'likesTotal' => $post->reactions()->count(),
            'commentsTotal' => $post->appComments()->count(),
            'likes' => $post->reactions()->with('reactor')->latest('id')->limit($this->likesShown)->get(),
            'comments' => $post->appComments()->with('author')->latest('id')->limit($this->commentsShown)->get(),
        ]);
    }
}
