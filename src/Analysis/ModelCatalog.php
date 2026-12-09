<?php

namespace ClarionApp\ProjectPortfolio\Analysis;

use ClarionApp\LlmClient\Contracts\OneShotModelRequests;
use ClarionApp\LlmClient\Models\LanguageModel;
use ClarionApp\LlmClient\Models\Server;

/**
 * The read-only list of llm-client's model servers and their models.
 *
 * The only class in the package that reads llm-client's Server and
 * LanguageModel rows. It reads names and ids only (never a server's address
 * or token) and never writes. Trashed rows are not listed.
 */
class ModelCatalog
{
    /** The one-shot model service is installed on this node. */
    public function available(): bool
    {
        return class_exists(Server::class) && app()->bound(OneShotModelRequests::class);
    }

    /** @return list<array{id: string, name: string}> the live servers, by name */
    public function servers(): array
    {
        return Server::query()
            ->orderBy('name')
            ->orderBy('id')
            ->get(['id', 'name'])
            ->map(static fn (Server $server): array => [
                'id'   => (string) $server->getAttribute('id'),
                'name' => (string) $server->getAttribute('name'),
            ])
            ->values()
            ->all();
    }

    /** @return list<string> the live model names of a live server, sorted */
    public function models(string $serverId): array
    {
        if ($this->serverName($serverId) === null) {
            return [];
        }

        return LanguageModel::query()
            ->where('server_id', $serverId)
            ->orderBy('name')
            ->pluck('name')
            ->map(static fn ($name): string => (string) $name)
            ->unique()
            ->values()
            ->all();
    }

    /** The name of a live server; null when it is absent or trashed. */
    public function serverName(?string $id): ?string
    {
        if ($id === null || $id === '') {
            return null;
        }

        $name = Server::query()->whereKey($id)->value('name');

        return $name === null ? null : (string) $name;
    }

    /** The model is a live model of the live server. */
    public function isListed(string $serverId, string $model): bool
    {
        if ($this->serverName($serverId) === null) {
            return false;
        }

        return LanguageModel::query()
            ->where('server_id', $serverId)
            ->where('name', $model)
            ->exists();
    }
}
