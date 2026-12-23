<?php

namespace App\Notifications;

use App\Models\Contract;
use App\Models\Workspace;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * A contract or warranty of yours needs a decision soon (category: reminders): it renews or ends, and there may be
 * a last day to cancel. Sent by `app:process-contracts` to the person who added the entry — once, or as a series
 * they designed ("Reminder 2 of 5"); `$headline` is worded for their calendar day ("“Hetzner server” renews on
 * 14 Jan 2027. Cancel by 15 Dec 2026." / "The warranty for “Bosch dishwasher” ends on 14 Mar 2028.").
 *
 * While more reminders will follow, the text says how to stop them: on the entry itself ("Stop reminding me").
 * The link only opens it — nothing in a notification or an email changes anything by being opened.
 */
class ContractReminderNotification extends CatalogNotification
{
    /** An entry deleted before the queue got to it needs no reminder (and leaves no failed job). */
    public $deleteWhenMissingModels = true;

    public function __construct(
        public readonly Contract $contract,
        public readonly Workspace $workspace,
        public readonly string $headline,
        public readonly ?string $costLine = null,
        /** Which reminder of the series this is (1-based), and how many the series has. */
        public readonly int $number = 1,
        public readonly int $total = 1,
    ) {}

    public function catalogType(): string
    {
        return 'contract_reminder';
    }

    protected function message(object $notifiable): array
    {
        return [
            'title' => $this->headline,
            'body' => implode(' · ', array_filter([
                $this->total > 1 ? "Reminder {$this->number} of {$this->total}" : null,
                $this->costLine,
                $this->moreFollow() ? 'Open it to stop the reminders' : null,
            ])),
            'url' => route('contracts.show', [$this->workspace->slug, $this->contract->uuid]),
            'project_name' => "{$this->workspace->name} · Contracts",
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $thing = $this->contract->isWarranty() ? 'warranty' : 'contract';
        $mail = $this->brandedMail($notifiable, $this->catalogType())
            ->subject($this->headline)
            ->eyebrow("{$this->workspace->name} · Contracts")
            ->headline($this->headline)
            ->quote($this->costLine)
            ->context($this->workspace->name);
        if ($this->total > 1) {
            $mail->line("This is reminder {$this->number} of {$this->total}.".($this->moreFollow() ? " To get no more of them, open the {$thing} and choose “Stop reminding me”." : ''));
        }

        return $mail->action("Open the {$thing}", route('contracts.show', [$this->workspace->slug, $this->contract->uuid]));
    }

    private function moreFollow(): bool
    {
        return $this->number < $this->total;
    }
}
