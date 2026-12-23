<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\InteractsWithContracts;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('Read one contract or warranty by uuid (from list_contracts) with its notes and everything derived: status, the end of the running term, the last day to act, cost per month and year, and where its reminder series stands.')]
class GetContractTool extends Tool
{
    use InteractsWithContracts;

    public function handle(Request $request): Response|ResponseFactory
    {
        $v = $request->validate([
            'workspace' => 'required|string',
            'contract' => 'required|string|max:64',
        ]);
        $user = $request->user();

        return $this->guard(function () use ($user, $v) {
            $workspace = $this->workspaceForUser($user, $v['workspace']);
            $contract = $this->contractFor($user, $workspace, $v['contract']);

            return Response::structured([
                'contract' => $this->contractSummaries($contract->newCollection([$contract]), $user, $workspace, withNotes: true)[0],
            ]);
        });
    }

    /** @return array<string, JsonSchema> */
    public function outputSchema(JsonSchema $schema): array
    {
        return ['contract' => $this->contractSchema($schema)];
    }

    /** @return array<string, JsonSchema> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'workspace' => $schema->string()->description('The workspace slug.')->required(),
            'contract' => $schema->string()->description('The uuid of the contract or warranty (from list_contracts).')->required(),
        ];
    }
}
