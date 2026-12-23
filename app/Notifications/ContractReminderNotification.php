<?php

namespace App\Notifications;

use App\Models\Contract;
use App\Models\Workspace;

/**
 * A contract of yours needs a decision soon (category: reminders): it renews or ends, and there may be a last
 * day to cancel. Sent once per contract and term by `app:process-contracts`, to the person who added the
 * contract; `$whatHappens` is worded for their calendar day ("renews on 14 Jan 2027. Cancel by 15 Dec 2026.").
 */
class ContractReminderNotification extends CatalogNotification
{
    public function __construct(
        public readonly Contract $contract,
        public readonly Workspace $workspace,
        public readonly string $whatHappens,
        public readonly ?string $costLine = null,
    ) {}

    public function catalogType(): string
    {
        return 'contract_reminder';
    }

    protected function message(object $notifiable): array
    {
        return [
            'title' => "“{$this->contract->name}” {$this->whatHappens}",
            'body' => $this->costLine,
            'url' => route('contracts.show', [$this->workspace->slug, $this->contract->uuid]),
            'project_name' => "{$this->workspace->name} · Contracts",
        ];
    }
}
