<?php

namespace App\Services\Matching;

use App\Services\Audit\SecurityAudit;
use App\Services\MatchingServiceClient;
use Illuminate\Support\Facades\Validator;

final class MatchingSuggestions
{
    private const DOMAINS = ['required_majors' => 'major', 'must_have_keywords' => 'skill'];

    public static function available(int $program, array $detail): bool
    {
        return config('services.matching.suggestions_enabled') && MatchingAssessments::queueVisible($program)
            && $detail['pair_status'] === 'unresolved' && $detail['case']->status === 'open'
            && isset(self::DOMAINS[$detail['case']->rule]);
    }

    public function fetch(int $program, array $detail): array
    {
        if (! self::available($program, $detail)) {
            throw new AllocationProblem('matching_disabled', 404);
        }
        $case = $detail['case'];
        $domain = self::DOMAINS[$case->rule];
        $evidence = $detail['evidence'];
        // Only the scrubbed declaration and this rule's requirement, never CV prose.
        $terms = collect((array) $evidence['required'])->concat((array) $evidence['declared'])
            ->filter(static fn ($term) => is_string($term) && preg_match('/^[a-zA-Z\p{Arabic} .+#&()-]{1,100}$/uD', $term))
            ->uniqueStrict()->take(32)->values()->all();
        $registry = $detail['registry_version'];
        $pin = MatchingTerminology::active();
        if ($pin['registry_version'] !== $registry) {
            throw new AllocationProblem('review_stale');
        }
        try {
            $response = app(MatchingServiceClient::class)->suggestions([
                ...$pin, 'domain' => $domain, 'terms' => $terms,
            ]);
        } catch (MatchingServiceException) {
            throw new AllocationProblem('suggestions_unavailable');
        }

        $validator = Validator::make($response, [
            'model' => 'required|in:BAAI/bge-m3',
            'model_revision' => 'required|string|regex:/^[a-f0-9]{40}$/D',
            'preprocessing' => 'required|in:qualification-v1',
            'registry_version' => "required|in:$registry",
            'domain' => "required|in:$domain",
            'groups' => 'present|array|list|max:'.count($terms),
            'groups.*' => 'array:index,language,concepts',
            'groups.*.index' => ['required', 'integer:strict', 'distinct', 'min:0', 'max:'.(count($terms) - 1)],
            'groups.*.language' => 'required|in:ar,en',
            'groups.*.concepts' => 'required|array|list|max:3',
            'groups.*.concepts.*' => 'array:id,revision,en,ar',
            'groups.*.concepts.*.id' => ['required', "regex:/^$domain\\.[a-z][a-z0-9_]{0,63}$/D"],
            'groups.*.concepts.*.revision' => 'required|integer:strict|min:1',
            'groups.*.concepts.*.en' => 'required|string|max:150',
            'groups.*.concepts.*.ar' => 'required|string|max:150',
        ]);
        if ($validator->fails()) {
            throw new AllocationProblem('suggestions_unavailable');
        }
        $result = $validator->validated();
        foreach ($result['groups'] as $i => $group) {
            $result['groups'][$i]['term'] = $terms[$group['index']];
        }
        app(SecurityAudit::class)->access('view', 'matching_suggestions', $case->id, $program, ['revision' => $case->version]);

        return [...$result, 'version' => $case->version, 'fingerprint' => $case->fingerprint];
    }
}
