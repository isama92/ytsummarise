<?php

declare(strict_types=1);

namespace App\Services\Ai\Agents;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Attributes\Strict;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Promptable;

/**
 * The smallest structured prompt there is, for the ai:check command.
 *
 * A class rather than the SDK's agent() helper, because #[Strict] can only be put on a class and
 * the check is worth nothing unless it asks the way CreateSummary and TranslateSummary do.
 */
#[Strict]
class CheckStructuredOutput implements Agent, HasStructuredOutput
{
    use Promptable;

    /**
     * Get the instructions that the agent should follow.
     */
    public function instructions(): string
    {
        return 'Answer using the schema you were given.';
    }

    /**
     * Get the agent's structured output schema definition.
     *
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'ok' => $schema->boolean()->description('Always true.')->required(),
        ];
    }
}
