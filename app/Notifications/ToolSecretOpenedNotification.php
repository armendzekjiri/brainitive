<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * A secret link was opened and its creator asked to be told (Tools, v1.56.0; category: tools). Says which link
 * (its label, or when it was made) and when — never anything about the content or about who opened it. Takes
 * plain values, not the model: the row may already be without its payload, or gone, when a queued job runs.
 */
class ToolSecretOpenedNotification extends CatalogNotification
{
    public const TYPE = 'tool_secret_opened';

    public function __construct(
        public readonly ?string $label,
        public readonly ?string $createdAt,
        public readonly int $opens,
        public readonly int $maxOpens,
        public readonly string $openedAt,
    ) {}

    public function catalogType(): string
    {
        return self::TYPE;
    }

    protected function message(object $notifiable): array
    {
        $zone = $notifiable instanceof User ? $notifiable->localTimezone() : (string) config('app.timezone');
        $when = fn (string $time) => Carbon::parse($time)->setTimezone($zone)->format('M j, Y \a\t H:i');

        $which = filled($this->label)
            ? 'Your secret link “'.trim((string) $this->label).'”'
            : ($this->createdAt ? 'Your secret link from '.$when($this->createdAt) : 'One of your secret links');

        $body = 'Opened on '.$when($this->openedAt).' ('.$zone.'), open '.$this->opens.' of '.$this->maxOpens.'.';
        $body .= $this->opens >= $this->maxOpens
            ? ' It is used up now and its content is deleted.'
            : ' It can be opened '.($this->maxOpens - $this->opens).' more '.($this->maxOpens - $this->opens === 1 ? 'time' : 'times').'.';

        return [
            'title' => $which.' was opened',
            'body' => $body,
            'url' => route('tools.secrets.index'),
            'actor' => null,
            'project_name' => 'Tools · One-time secret',
            'subject_key' => null,
        ];
    }
}
