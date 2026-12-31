<?php

namespace App\Http\Requests;

use App\Models\User;
use App\Models\WebhookEvent;
use App\Support\WebhookDomainType;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

class StoreWebhookDomainRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->attributes->get('webhookUser') instanceof User;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'domain' => ['required', 'string', 'max:255'],
            'domain_type' => ['required', 'integer', 'in:1,2,3'],
            'api_key' => ['required', 'string', 'max:1000'],
            'notes' => ['nullable', 'string', 'max:500'],
            'category' => ['nullable', 'string', 'max:255'],
            'group' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'domain.required' => 'Enter a domain name.',
            'domain.max' => 'Domain name must be 255 characters or fewer.',
            'domain_type.required' => 'Choose a domain type.',
            'domain_type.in' => 'Choose a valid domain type.',
            'api_key.required' => 'Enter an API key.',
            'api_key.max' => 'API key must be 1000 characters or fewer.',
            'notes.max' => 'Notes must be 500 characters or fewer.',
        ];
    }

    protected function prepareForValidation(): void
    {
        $resolved = WebhookDomainType::resolve($this->input('domain_type'));

        if ($resolved !== null) {
            $this->merge(['domain_type' => $resolved]);
        }
    }

    protected function failedValidation(Validator $validator): void
    {
        $user = $this->attributes->get('webhookUser');
        $type = WebhookDomainType::resolve($this->input('domain_type'));

        WebhookEvent::record(
            $user instanceof User ? (int) $user->id : null,
            'rejected',
            422,
            (string) ($validator->errors()->first() ?: 'The webhook payload is invalid.'),
            is_string($this->input('domain')) ? trim($this->input('domain')) : null,
            $type !== null ? WebhookDomainType::label($type) : null,
        );

        throw (new ValidationException($validator))
            ->errorBag($this->errorBag)
            ->redirectTo($this->getRedirectUrl());
    }
}
