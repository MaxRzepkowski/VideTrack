<?php

namespace App\Http\Requests\Settings;

use App\Models\WebhookEndpoint;
use App\Support\Payload;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The part of an endpoint the user owns: what to call it, whether it is
 * listening, and whose playback on the server counts as theirs.
 */
class UpdateWebhookEndpointRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'label' => ['nullable', 'string', 'max:'.WebhookEndpoint::LABEL_MAX],
            // Not sent while the switch was not moved.
            'enabled' => ['sometimes', 'boolean'],
            // Empty means "whoever plays it", which is what a server with
            // one person on it wants.
            'server_username' => ['nullable', 'string', 'max:'.WebhookEndpoint::USERNAME_MAX],
        ];
    }

    public function label(): ?string
    {
        return Payload::string($this->all(), 'label');
    }

    /** Null leaves it as it is. */
    public function enabled(): ?bool
    {
        return $this->has('enabled') ? $this->boolean('enabled') : null;
    }

    public function serverUsername(): ?string
    {
        return Payload::string($this->all(), 'server_username');
    }
}
