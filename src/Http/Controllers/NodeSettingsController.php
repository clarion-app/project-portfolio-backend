<?php

namespace ClarionApp\ProjectPortfolio\Http\Controllers;

use ClarionApp\ProjectPortfolio\Http\Requests\AllowedLocationRequest;
use ClarionApp\ProjectPortfolio\Http\Requests\NodeSettingRequest;
use ClarionApp\ProjectPortfolio\Http\Resources\NodeSettingsResource;
use ClarionApp\ProjectPortfolio\Settings\NodeSettingRefusal;
use ClarionApp\ProjectPortfolio\Settings\NodeSettings;
use ClarionApp\ProjectPortfolio\Settings\NodeSettingsWriter;
use ClarionApp\ProjectPortfolio\Settings\RemovalImpact;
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
     * Save one of this node's portfolio settings.
     */
    public function update(NodeSettingRequest $request, string $setting): JsonResponse
    {
        return $this->answer($this->writer->save(NodeIdentity::current(), $setting, $request->settingValue()));
    }

    /**
     * Reset one of this node's portfolio settings to the node's configuration.
     */
    public function reset(string $setting): JsonResponse
    {
        return $this->answer($this->writer->reset(NodeIdentity::current(), $setting));
    }

    /**
     * Add an allowed location on this node.
     */
    public function addLocation(AllowedLocationRequest $request): JsonResponse
    {
        return $this->answer($this->writer->addLocation(NodeIdentity::current(), $request->locationPath(), $request->confirmWholeDisk()));
    }

    /**
     * Count this node's projects that only this allowed location allows.
     */
    public function removal(string $key): JsonResponse
    {
        $count = RemovalImpact::count(NodeIdentity::current(), $key);

        if ($count instanceof NodeSettingRefusal) {
            return response()->json($count->body(), 422);
        }

        return response()->json(['key' => $key, 'affected_projects' => $count]);
    }

    /**
     * Remove an allowed location on this node.
     */
    public function removeLocation(string $key): JsonResponse
    {
        return $this->answer($this->writer->removeLocation(NodeIdentity::current(), $key));
    }

    /** The refusal's 422 body, or the full settings body as now in effect. */
    private function answer(?NodeSettingRefusal $refusal): JsonResponse
    {
        if ($refusal !== null) {
            return response()->json($refusal->body(), 422);
        }

        return response()->json(NodeSettingsResource::for(NodeSettings::current()));
    }
}
