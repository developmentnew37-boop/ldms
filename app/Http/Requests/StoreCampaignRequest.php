<?php

namespace App\Http\Requests;

use App\Models\CampaignDomain;
use App\Models\User;
use App\Services\CreateCampaign;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreCampaignRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() instanceof User;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'chunksize' => ['required', 'integer', 'min:1'],
            'links_per_site' => ['required', 'integer', 'min:1'],
            'description' => ['nullable', 'string'],
            'domain_ids' => ['required', 'array', 'min:1'],
            'domain_ids.*' => ['integer', 'distinct'],
            'keywords' => ['required', 'string'],
            'urls' => ['required', 'string'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Enter a campaign name.',
            'name.max' => 'Campaign name must be 255 characters or fewer.',
            'chunksize.required' => 'Enter a chunk size.',
            'chunksize.integer' => 'Chunk size must be a whole number.',
            'chunksize.min' => 'Chunk size must be at least 1.',
            'links_per_site.required' => 'Enter how many links each site should receive.',
            'links_per_site.integer' => 'Links per site must be a whole number.',
            'links_per_site.min' => 'Links per site must be at least 1.',
            'domain_ids.required' => 'Select at least one domain.',
            'domain_ids.min' => 'Select at least one domain.',
            'domain_ids.*.distinct' => 'Remove duplicate domains from the selection.',
            'keywords.required' => 'Paste at least one keyword.',
            'urls.required' => 'Paste at least one URL.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $user = $this->user();

            if (! $user instanceof User) {
                return;
            }

            $this->validateDomains($validator, $user);
            $this->validatePairs($validator);
        });
    }

    /**
     * @return array{
     *     name: string,
     *     chunksize: int,
     *     links_per_site: int,
     *     description: string|null,
     *     domain_ids: list<int>,
     *     pairs: list<array{keyword: string, link: string}>
     * }
     */
    public function payload(): array
    {
        $validated = $this->validated();
        $description = trim((string) ($validated['description'] ?? ''));

        return [
            'name' => trim((string) $validated['name']),
            'chunksize' => (int) $validated['chunksize'],
            'links_per_site' => (int) $validated['links_per_site'],
            'description' => $description === '' ? null : $description,
            'domain_ids' => array_values(array_map('intval', $validated['domain_ids'])),
            'pairs' => $this->pairs(),
        ];
    }

    private function validateDomains(Validator $validator, User $user): void
    {
        /** @var list<int> $domainIds */
        $domainIds = array_values(array_map('intval', $this->input('domain_ids', [])));

        if ($domainIds === []) {
            return;
        }

        $query = CampaignDomain::query()->whereIn('id', $domainIds);

        if (! $this->managesEveryDomain($user)) {
            $query->where('user_id', $user->id);
        }

        $allowedIds = $query->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $missing = array_values(array_diff($domainIds, $allowedIds));

        if ($missing !== []) {
            $validator->errors()->add('domain_ids', 'Choose domains you can use.');
        }
    }

    private function validatePairs(Validator $validator): void
    {
        $keywords = $this->lines((string) $this->input('keywords', ''));
        $urls = $this->lines((string) $this->input('urls', ''));

        if ($keywords === [] && $urls === []) {
            $validator->errors()->add('keywords', 'Paste at least one keyword.');
            $validator->errors()->add('urls', 'Paste at least one URL.');

            return;
        }

        if (count($keywords) !== count($urls)) {
            $validator->errors()->add('keywords', 'Keyword and URL line counts must match.');
            $validator->errors()->add('urls', 'Keyword and URL line counts must match.');

            return;
        }

        if (count($keywords) > CreateCampaign::MAX_PAIRS) {
            $validator->errors()->add('keywords', 'You can add up to '.CreateCampaign::MAX_PAIRS.' keyword and URL pairs.');

            return;
        }

        $seen = [];

        foreach ($keywords as $index => $keyword) {
            $line = $index + 1;
            $url = $urls[$index];

            if ($keyword === '') {
                $validator->errors()->add('keywords', "Keyword on line {$line} is empty.");

                return;
            }

            if (mb_strlen($keyword) > 1000) {
                $validator->errors()->add('keywords', "Keyword on line {$line} must be 1000 characters or fewer.");

                return;
            }

            if ($url === '') {
                $validator->errors()->add('urls', "URL on line {$line} is empty.");

                return;
            }

            if (mb_strlen($url) > 1000) {
                $validator->errors()->add('urls', "URL on line {$line} must be 1000 characters or fewer.");

                return;
            }

            if (filter_var($url, FILTER_VALIDATE_URL) === false) {
                $validator->errors()->add('urls', "URL on line {$line} is not valid.");

                return;
            }

            $key = mb_strtolower($url);

            if (isset($seen[$key])) {
                $validator->errors()->add('urls', "URL on line {$line} is duplicated in this campaign.");

                return;
            }

            $seen[$key] = true;
        }
    }

    /**
     * @return list<array{keyword: string, link: string}>
     */
    private function pairs(): array
    {
        $keywords = $this->lines((string) $this->input('keywords', ''));
        $urls = $this->lines((string) $this->input('urls', ''));
        $pairs = [];

        foreach ($keywords as $index => $keyword) {
            $pairs[] = [
                'keyword' => $keyword,
                'link' => $urls[$index],
            ];
        }

        return $pairs;
    }

    /**
     * @return list<string>
     */
    private function lines(string $value): array
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $value);
        $parts = explode("\n", $normalized);

        while ($parts !== [] && trim((string) end($parts)) === '') {
            array_pop($parts);
        }

        return array_map(static fn (string $line): string => trim($line), $parts);
    }

    private function managesEveryDomain(User $user): bool
    {
        return in_array($user->role, ['super_admin', 'admin'], true);
    }
}
