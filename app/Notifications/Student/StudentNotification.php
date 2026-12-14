<?php

namespace App\Notifications\Student;

use App\Models\Student;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Base for what students are told about things that concern them: a
 * payment, a new charge, published results or timetables, an election…
 *
 * Every notification has the same shape, so the in-app list, Ably and push
 * all show the same title and body:
 *   { type, title, body, ...ids, route? }
 * The body may mark key values with **bold** (the app renders it; push
 * strips it). Only ids go next to it: no amounts or names outside the text.
 *
 * Sent after the surrounding transaction commits, on the queue: a payment
 * that rolls back is never announced.
 *
 * Students get these in the app only: the in-app list (database), live on
 * Ably (broadcast) and as a push (which follows the database notification).
 * Never by email. A few of these also go to teachers and school admins
 * (elections); for them a class can keep email with $mail.
 */
abstract class StudentNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /** Also email recipients who are not students (teachers, school admins). */
    protected bool $mail = false;

    public function __construct()
    {
        $this->afterCommit();
    }

    /** Machine name, e.g. "tuition_fee_payment_received" (config/push.php maps it to a category). */
    abstract public function type(): string;

    abstract public function title(): string;

    abstract public function body(): string;

    /** Identifiers the app needs to open the right screen (string values). */
    public function ids(): array
    {
        return [];
    }

    /** An app screen to open (must be one the app allows), or null to let the app pick by type. */
    public function route(): ?string
    {
        return null;
    }

    /** Text for an email button, with route(). */
    protected function mailAction(): ?string
    {
        return null;
    }

    public function via(object $notifiable): array
    {
        $channels = ['database', 'broadcast'];
        if ($this->mail && ! $notifiable instanceof Student && ! empty($notifiable->email)) {
            $channels[] = 'mail';
        }
        return $channels;
    }

    public function toArray(object $notifiable): array
    {
        return array_filter([
            'type' => $this->type(),
            'title' => $this->title(),
            'body' => $this->body(),
            'route' => $this->route(),
        ] + array_map('strval', array_filter($this->ids(), fn ($v) => $v !== null && $v !== '')), fn ($v) => $v !== null);
    }

    /**
     * The "type" on Ably: the same machine name as in the in-app list and the
     * push (Laravel would put the class name there instead).
     */
    public function broadcastType(): string
    {
        return $this->type();
    }

    public function toBroadcast(object $notifiable): BroadcastMessage
    {
        return new BroadcastMessage($this->toArray($notifiable));
    }

    public function toMail(object $notifiable): MailMessage
    {
        $name = trim((string) ($notifiable->first_name ?? $notifiable->name ?? ''));

        return (new MailMessage())
            ->subject($this->title())
            ->greeting($name !== '' ? "Hello {$name}," : 'Hello,')
            ->line(str_replace('**', '', $this->body()))
            ->line('You can see the details in Smart School Suite.');
    }
}
