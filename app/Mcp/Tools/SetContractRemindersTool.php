<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\InteractsWithContracts;
use App\Support\Contracts\Contracts;
use App\Support\Mcp\ResourceLocator;
use App\Support\Mcp\ToolError;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[IsIdempotent]
#[Description('"Stop reminding me" for a contract or warranty: stopped true ends the reminders for the term that runs today (the user has decided; the next term reminds again), stopped false switches them back on. It does not change how the reminder is set up: update_contract does that. For the person who added the entry, or anyone who may change it.')]
class SetContractRemindersTool extends Tool
{
    use InteractsWithContracts;

    public function handle(Request $request): Response|ResponseFactory
    {
        $v = $request->validate([
            'workspace' => 'required|string',
            'contract' => 'required|string|max:64',
            'stopped' => 'required|boolean',
        ]);
        $user = $request->user();

        return $this->guard(function () use ($user, $v) {
            $workspace = $this->workspaceForUser($user, $v['workspace']);
            $contract = $this->contractFor($user, $workspace, $v['contract']);
            $this->authorizeFor($user, 'stopReminders', $contract);

            if (filter_var($v['stopped'], FILTER_VALIDATE_BOOLEAN)) {
                if (! Contracts::stopReminders($contract, $user)) {
                    throw new ToolError('Without an end date there are no reminders to stop.');
                }
            } else {
                Contracts::resumeReminders($contract);
            }

            $contract = $contract->fresh()->setRelation('workspace', $workspace);
            $contract->collection?->setRelation('workspace', $workspace);

            return Response::structured([
                'contract' => $this->contractSummaries($contract->newCollection([$contract]), $user, $workspace, withNotes: true)[0],
                'location' => ResourceLocator::locate($contract),
            ]);
        });
    }

    /** @return array<string, JsonSchema> */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'contract' => $this->contractSchema($schema),
            'location' => ResourceLocator::outputSchema($schema),
        ];
    }

    /** @return array<string, JsonSchema> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'workspace' => $schema->string()->description('The workspace slug.')->required(),
            'contract' => $schema->string()->description('The uuid of the contract or warranty (from list_contracts).')->required(),
            'stopped' => $schema->boolean()->description('true = no more reminders for the running term; false = remind again.')->required(),
        ];
    }
}
