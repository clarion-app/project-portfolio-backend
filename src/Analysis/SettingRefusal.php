<?php

namespace ClarionApp\ProjectPortfolio\Analysis;

/**
 * The refusals of a save or a Test of the analysis model choice, in the
 * order they are decided. Each sentence is fixed, at most 255 characters,
 * and names no address, key, user id or node id.
 */
enum SettingRefusal: string
{
    case AssistantUnavailable = 'assistant_unavailable';
    case NodeNotConfigured = 'node_not_configured';
    case Invalid = 'invalid';
    case UnknownServer = 'unknown_server';
    case ModelTooLong = 'model_too_long';
    case ModelNotListed = 'model_not_listed';

    public function message(): string
    {
        return match ($this) {
            self::AssistantUnavailable => 'The assistant is not installed on this node, so no analysis model can be chosen here.',
            self::NodeNotConfigured    => 'This node has no node id yet, so no analysis model can be chosen here. The node owner must finish the node\'s setup.',
            self::Invalid              => 'Choose a model server and a model.',
            self::UnknownServer        => 'That model server is not known to the assistant on this node.',
            self::ModelTooLong         => 'The model name must be at most 255 characters.',
            self::ModelNotListed       => 'That model is not listed on the chosen server. Refresh the server\'s model list in the assistant\'s settings.',
        };
    }

    /** @return array{reason: string, message: string} the API's 422 body */
    public function body(): array
    {
        return ['reason' => $this->value, 'message' => $this->message()];
    }
}
