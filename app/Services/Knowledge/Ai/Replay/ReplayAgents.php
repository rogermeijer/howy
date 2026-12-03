<?php

namespace App\Services\Knowledge\Ai\Replay;

use Laravel\Ai\Contracts\Agent;
use ReflectionClass;
use ReflectionNamedType;

/**
 * The agent a kept call was made with, made again from its name. An agent
 * that comes in variants (with or without the clients and projects) is the
 * variant whose instructions are the ones that were sent.
 */
class ReplayAgents
{
    /**
     * @return array{agent: Agent, same_instructions: bool}|null
     */
    public function for(string $name, ?string $instructions): ?array
    {
        $class = 'App\\Services\\Knowledge\\Ai\\Agents\\'.$name;

        if (! class_exists($class) || ! is_subclass_of($class, Agent::class)) {
            return null;
        }

        $variants = $this->variants($class);

        foreach ($variants as $agent) {
            if ((string) $agent->instructions() === (string) $instructions) {
                return ['agent' => $agent, 'same_instructions' => true];
            }
        }

        // The prompt was rewritten since: what comes back says what that did.
        return $variants === [] ? null : ['agent' => $variants[0], 'same_instructions' => false];
    }

    /**
     * @param  class-string<Agent>  $class
     * @return list<Agent>
     */
    private function variants(string $class): array
    {
        $parameters = (new ReflectionClass($class))->getConstructor()?->getParameters() ?? [];
        $sets = [[]];

        foreach ($parameters as $parameter) {
            $type = $parameter->getType();
            $name = $type instanceof ReflectionNamedType ? $type->getName() : null;

            $values = match (true) {
                $name === 'bool' => [false, true],
                $name === 'string' => ['replay'],
                $parameter->isDefaultValueAvailable() => [$parameter->getDefaultValue()],
                default => null,
            };

            if ($values === null) {
                return [];
            }

            $sets = array_merge(...array_map(fn (array $set): array => array_map(fn (mixed $value): array => [...$set, $value], $values), $sets));
        }

        return array_map(fn (array $arguments): Agent => new $class(...$arguments), $sets);
    }
}
