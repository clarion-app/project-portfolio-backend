<?php

namespace ClarionApp\ProjectPortfolio\Http\Controllers;

use ClarionApp\ProjectPortfolio\Http\Requests\AllowedLocationRequest;
use ClarionApp\ProjectPortfolio\Http\Resources\NodeSettingsResource;
use ClarionApp\ProjectPortfolio\Settings\NodeSettings;
use ClarionApp\ProjectPortfolio\Settings\NodeSettingsWriter;
use ClarionApp\ProjectPortfolio\Support\NodeIdentity;
use Illuminate\Http\JsonResponse;

/**
 * This node's portfolio settings (any signed-in user sees and changes the
 * node's one set). A change touches only the node's settings row; every
 * change answers the full settings body, and every refusal answers
 * `422 { reason, message }` with a fixed sentence and changes nothing.
 */
class NodeSettingsController
{
    public function __construct(private readonly NodeSettingsWriter $writer) {}

    /**
     * Show this node's portfolio settings: allowed locations, pulling, intervals and model request limits.
     */
    public function show(): JsonResponse
    {
        return response()->json(NodeSettingsResource::for(NodeSettings::current()));
    }

    /**
     * Add an allowed location on this node.
     */
    public function addLocation(AllowedLocationRequest $request): JsonResponse
    {
        $refusal = $this->writer->addLocation(NodeIdentity::current(), $request->locationPath(), $request->confirmWholeDisk());

        if ($refusal !== null) {
            return response()->json($refusal->body(), 422);
        }

        return response()->json(NodeSettingsResource::for(NodeSettings::current()));
    }
}
