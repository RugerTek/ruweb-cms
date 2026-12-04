<?php

namespace App\Services\SupportAccess;

use App\Models\SupportSession;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The notice on the admin home that tells the client's administrators that RügerTek support entered: who, when and
 * why (docs/operations/support-access.md#client-notice). Shown for DAYS days after each entry or until that
 * administrator dismisses it; never to editors nor to the support accounts themselves. A sensitive action support does
 * after the dismissal (SupportSensitiveActions), even in a session that was already announced, shows it again.
 */
class SupportNotices
{
    public const DAYS = 7;

    public function visibleTo(?User $user): bool
    {
        return $user !== null && $user->isAdmin() && ! $user->isSupport();
    }

    /**
     * Support sessions to announce to this user, newest first.
     *
     * @return Collection<int, SupportSession>
     */
    public function for(?User $user): Collection
    {
        if (! $this->visibleTo($user)) {
            return collect();
        }
        $since = $this->since($user);

        return SupportSession::query()
            ->where(fn ($query) => $query->where('started_at', '>', $since)
                ->orWhereHas('audits', fn ($audits) => SupportSensitiveActions::applied($audits)->where('at', '>', $since)))
            ->orderByDesc('started_at')->orderByDesc('id')->limit(20)->get();
    }

    /**
     * The sensitive actions to tell this user about, oldest first, in plain words: every one done after since(), also
     * in a session older than the 20 that for() lists.
     *
     * @return list<string>
     */
    public function actionLines(?User $user): array
    {
        if (! $this->visibleTo($user)) {
            return [];
        }
        $since = $this->since($user);
        $sessions = SupportSession::query()
            ->whereHas('audits', fn ($audits) => SupportSensitiveActions::applied($audits)->where('at', '>', $since))
            ->get(['id']);

        return app(SupportSensitiveActions::class)->linesFor($sessions, $since);
    }

    /**
     * From when entries and sensitive actions are new to this administrator: DAYS days ago, or the moment they last
     * dismissed the notice when that is later. The actions are compared by their own time (`support_audit.at`), not
     * by when their session started.
     */
    public function since(User $user): Carbon
    {
        $since = Carbon::now()->subDays(self::DAYS);
        $dismissed = DB::table('support_notice_dismissals')->where('user_id', $user->id)->value('dismissed_at');

        return $dismissed !== null && Carbon::parse($dismissed)->isAfter($since) ? Carbon::parse($dismissed) : $since;
    }

    public function dismiss(User $user): void
    {
        DB::table('support_notice_dismissals')->upsert(
            [['user_id' => $user->id, 'dismissed_at' => Carbon::now()]],
            ['user_id'],
            ['dismissed_at'],
        );
    }

    /** «hoy a las 15:20», «ayer a las 09:05», «el 24/11 a las 18:00», in the site's time zone. */
    public function when(Carbon $at): string
    {
        $local = $at->copy()->timezone(config('app.timezone'));
        $today = Carbon::now(config('app.timezone'))->startOfDay();
        $time = $local->format('H:i');
        if ($local->isSameDay($today)) {
            return __('support.notice.today', ['time' => $time]);
        }
        if ($local->isSameDay($today->copy()->subDay())) {
            return __('support.notice.yesterday', ['time' => $time]);
        }

        return __('support.notice.on_date', ['date' => $local->format('d/m'), 'time' => $time]);
    }
}
