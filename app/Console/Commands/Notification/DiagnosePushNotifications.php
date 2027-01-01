<?php

namespace App\Console\Commands\Notification;

use App\Models\PushDelivery;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\UserDevices;
use App\Services\Push\FcmPushGateway;
use App\Services\Push\FirebaseCredentials;
use App\Services\Push\NotificationPreferenceService;
use App\Services\Push\PushGateway;
use App\Services\Push\PushMessage;
use App\Services\Push\PushResult;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Says why phones do (not) get push notifications, step by step, the way
 * a push travels: switched on -> credentials -> FCM accepts them -> a queue
 * worker sends the jobs -> the person has a registered device -> what FCM
 * answered for recent pushes. With --student or --teacher it looks at one person; with
 * --send it pushes a test straight to their devices and prints FCM's answer.
 *
 * Never prints a token or a credential: tokens are shortened to their last
 * characters and only the service account's project and e-mail domain show.
 *
 *   php artisan push:diagnose
 *   php artisan push:diagnose --student=jane@example.com --send
 *   php artisan push:diagnose --teacher=ada@example.com --send
 */
class DiagnosePushNotifications extends Command
{
    protected $signature = 'push:diagnose
        {--student= : A student id, e-mail or matricule: show their devices and recent pushes}
        {--teacher= : A teacher id or e-mail: the same for a teacher}
        {--send : With --student or --teacher, push a test notification to their devices now (bypasses the queue) and show what FCM answered}';

    protected $description = 'Check every step push notifications need, and optionally send a test push to a student or teacher';

    private bool $healthy = true;

    public function handle(PushGateway $gateway): int
    {
        $this->line('<options=bold>Push notifications</>');

        $this->check(config('push.enabled'), 'FCM_ENABLED is true', 'FCM_ENABLED is not true: no push is ever queued. Set FCM_ENABLED=true in Infisical and redeploy.');

        $projectId = (string) config('push.project_id');
        $credentials = null;
        try {
            $credentials = FirebaseCredentials::parse(config('push.credentials'));
            $domain = Str::after((string) $credentials['client_email'], '@');
            $this->good("FIREBASE_CREDENTIALS is a service account of project {$credentials['project_id']} ({$domain})");
        } catch (RuntimeException $e) {
            $this->bad($e->getMessage() . ' Store the Firebase Admin service-account JSON in Infisical as FIREBASE_CREDENTIALS.');
        }

        if ($credentials) {
            $this->check(
                $projectId === '' || $projectId === $credentials['project_id'],
                'FCM_PROJECT_ID matches the service account' . ($projectId === '' ? ' (not set: the account\'s project is used)' : ''),
                "FCM_PROJECT_ID is {$projectId} but the service account is from {$credentials['project_id']}.",
            );
            $this->line('    The apps use project <comment>smartschoolsuite-60e0b</comment> (google-services.json); tokens only work with a service account from that project.');
        }

        if ($credentials && $gateway instanceof FcmPushGateway) {
            $verified = $gateway->verifyCredentials();
            $this->check($verified['ok'], $verified['message'], "{$verified['code']}: {$verified['message']}");
        }

        $this->queue();
        $this->devices();
        $this->deliveries();

        if ($this->option('student')) {
            $key = (string) $this->option('student');
            return $this->person('student', $key, Student::where('id', $key)->orWhere('email', $key)->orWhere('matricule', $key)->first(), $gateway);
        }
        if ($this->option('teacher')) {
            $key = (string) $this->option('teacher');
            return $this->person('teacher', $key, Teacher::where('id', $key)->orWhere('email', $key)->first(), $gateway);
        }

        $this->newLine();
        $this->line($this->healthy ? '<info>No problem found on the server.</info> If a phone still gets nothing, run with --student=… --send (or --teacher=…).' : '<error>Fix the steps marked ✗ above.</error>');
        return $this->healthy ? self::SUCCESS : self::FAILURE;
    }

    private function queue(): void
    {
        $connection = (string) config('queue.default');
        $queue = (string) config('push.queue');
        if ($connection === 'sync') {
            $this->good('Queue connection is "sync": pushes are sent during the request');
            return;
        }
        if ($connection !== 'database' || ! Schema::hasTable('jobs')) {
            $this->line("  • Queue connection is \"{$connection}\": make sure a worker runs `queue:work --queue={$queue},default`.");
            return;
        }

        $waiting = DB::table('jobs')->where('queue', $queue);
        $count = (clone $waiting)->count();
        $oldest = (clone $waiting)->min('created_at');
        $age = $oldest ? now()->getTimestamp() - (int) $oldest : 0;
        $this->check(
            $age < 300,
            "Queue \"{$queue}\": {$count} job(s) waiting" . ($count ? ', oldest ' . $age . 's' : ''),
            "Queue \"{$queue}\": {$count} job(s) waiting, the oldest for " . round($age / 60) . " min. No worker is taking them: the worker must run `queue:work --queue={$queue},default` (docker/laravel-queue-worker.conf).",
        );

        if (Schema::hasTable('failed_jobs')) {
            $failed = DB::table('failed_jobs')->where('payload', 'like', '%SendPushNotification%')->where('failed_at', '>=', now()->subDays(7))->count();
            $this->check($failed === 0, 'No push job failed for good in the last 7 days', "{$failed} push job(s) failed for good in the last 7 days (see failed_jobs / the log).");
        }
    }

    private function devices(): void
    {
        $this->devicesOf('student', Student::class);
        $this->devicesOf('teacher', Teacher::class);
    }

    private function devicesOf(string $role, string $model): void
    {
        $devices = UserDevices::where('devicesable_type', (new $model())->getMorphClass());
        $total = (clone $devices)->count();
        $byPlatform = (clone $devices)->select('platform', DB::raw('count(*) as n'))->groupBy('platform')->pluck('n', 'platform')->all();
        $recent = (clone $devices)->where('last_used_at', '>=', now()->subDays(7))->count();
        $this->check(
            $total > 0,
            "{$total} {$role} device(s) registered (" . $this->pairs($byPlatform) . "), {$recent} seen in the last 7 days",
            "No {$role} device is registered: the apps never sent a token (POST {$role}/devices). Open the installed app signed in, allow notifications, and check again.",
        );
    }

    private function deliveries(): void
    {
        $since = now()->subDays(7);
        $rows = PushDelivery::where('created_at', '>=', $since)
            ->select('status', 'error_code', DB::raw('count(*) as n'))
            ->groupBy('status', 'error_code')
            ->get();
        if ($rows->isEmpty()) {
            $this->line('  • No push was attempted in the last 7 days.');
            return;
        }
        $this->line('  • Pushes in the last 7 days:');
        foreach ($rows as $row) {
            $this->line(sprintf('      %-14s %-24s %d', $row->status, $row->error_code ?? '', $row->n));
        }
        $sent = (int) $rows->where('status', PushDelivery::SENT)->sum('n');
        $broken = $rows->whereIn('error_code', ['CONFIGURATION', 'AUTHENTICATION_ERROR', 'THIRD_PARTY_AUTH_ERROR', 'PERMISSION_DENIED', 'UNAUTHENTICATED', 'SENDER_ID_MISMATCH'])->sum('n');
        $this->check($broken === 0 || $sent > 0, 'FCM accepted pushes recently', 'Recent pushes failed with credential or project errors (see the codes above).');
    }

    private function person(string $role, string $key, Student|Teacher|null $person, PushGateway $gateway): int
    {
        $this->newLine();
        if (! $person) {
            $this->error("No {$role} matches {$key}.");
            return self::FAILURE;
        }
        $this->line("<options=bold>" . ucfirst($role) . " {$person->id}</>");

        $devices = UserDevices::where('devicesable_type', $person->getMorphClass())->where('devicesable_id', (string) $person->id)->orderByDesc('last_used_at')->get();
        if ($devices->isEmpty()) {
            $this->bad("No device registered for this {$role}. In the installed app: sign in, allow notifications, then open Settings > Notifications (it re-sends the token).");
            return self::FAILURE;
        }
        foreach ($devices as $device) {
            $this->line(sprintf(
                '  • %s %s, app %s (%s), token …%s, last seen %s, %d failure(s)',
                $device->platform,
                $device->device_model ?? '',
                $device->app_version ?? '?',
                $device->app_build ?? '?',
                substr((string) $device->device_token, -6),
                $device->last_used_at?->diffForHumans() ?? 'never',
                (int) $device->failure_count,
            ));
        }

        $this->check(app(NotificationPreferenceService::class)->allowsPush($person, 'account'), "The {$role} has push turned on", "The {$role} turned push off in Settings > Notifications.");

        $recent = PushDelivery::whereIn('user_device_id', $devices->pluck('id'))->latest()->limit(5)->get();
        foreach ($recent as $delivery) {
            $this->line(sprintf('      %s  %-13s %s', $delivery->created_at, $delivery->status, $delivery->error_code ?? ''));
        }

        if (! $this->option('send')) {
            return $this->healthy ? self::SUCCESS : self::FAILURE;
        }

        $this->newLine();
        $this->line('<options=bold>Test push (straight to FCM)</>');
        $message = new PushMessage(
            'diagnose-' . Str::uuid(),
            'Test notification',
            'Push notifications reach this phone.',
            ['notification_id' => 'diagnose-' . Str::uuid(), 'type' => 'test', 'category' => 'account'],
            'account',
        );
        $delivered = false;
        foreach ($devices as $device) {
            try {
                $result = $gateway->send((string) $device->device_token, (string) $device->platform, $message);
            } catch (Throwable $e) {
                $result = PushResult::failed('UNEXPECTED', class_basename($e));
            }
            $ok = $result->status === PushResult::SENT;
            $delivered = $delivered || $ok;
            $this->line(sprintf('  %s %s …%s: %s', $ok ? '<info>✓</info>' : '<error>✗</error>', $device->platform, substr((string) $device->device_token, -6), $ok ? 'accepted by FCM' : "{$result->errorCode} {$result->errorMessage}"));
        }
        $this->line($delivered
            ? '  FCM accepted it. If the phone shows nothing: notifications are blocked for the SSS app in Android settings, or battery optimisation stops it (see the app docs).'
            : '  FCM did not accept it for any device: see the codes above.');

        return $delivered ? self::SUCCESS : self::FAILURE;
    }

    private function check(bool $ok, string $pass, string $fail): void
    {
        $ok ? $this->good($pass) : $this->bad($fail);
    }

    private function good(string $text): void
    {
        $this->line("  <info>✓</info> {$text}");
    }

    private function bad(string $text): void
    {
        $this->healthy = false;
        $this->line("  <error>✗</error> {$text}");
    }

    private function pairs(array $counts): string
    {
        return $counts === [] ? 'none' : implode(', ', array_map(fn ($k, $v) => "{$k} {$v}", array_keys($counts), $counts));
    }
}
