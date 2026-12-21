<?php

namespace App\Services\Matching;

use App\Models\TrainingProgram;

final class AssessmentBatch
{
    public const PINS = ['policy_version' => 'shadow-v2', 'registry_version' => 'test-v1'];

    private const RULES = [
        'allowed_cities' => [['city'], 'city_id', 'city_not_allowed'],
        'min_gpa' => [['gpa'], 'inclusive_minimum', 'below_minimum'],
        'min_year_of_study' => [['year_of_study'], 'inclusive_minimum', 'below_minimum'],
        'requires_full_time_commitment' => [['full_time_commitment'], 'boolean', 'commitment_declined'],
        'required_majors' => [['major', 'field'], 'registry', 'unresolved_major'],
        'must_have_keywords' => [['technical_skills'], 'registry', 'unverified_keyword'],
    ];

    private array $candidates;

    private array $positions;

    private array $applications = [];

    private array $requirements = [];

    public readonly string $fingerprint;

    public readonly array $inputs;

    public function __construct(TrainingProgram $program, bool $lock = false)
    {
        $this->inputs = $inputs = MatchingInputs::capture($program, $lock);
        $this->candidates = $inputs['candidates'];
        $this->positions = $inputs['positions'];
        foreach ($inputs['applications'] as $application) {
            $this->applications[$application->id] = self::digest([
                $program->id, self::PINS, $inputs['model'], $application->matching_revision, $application->cv_hash,
                $application->cv, $this->candidates[$application->id],
            ]);
        }
        foreach ($inputs['livePositions'] as $position) {
            $this->requirements[$position->id] = self::digest([
                $position->embedding_revision, $this->positions[$position->id],
            ]);
        }
        $this->fingerprint = self::digest([$this->applications, $this->requirements]);
    }

    public static function digest(array $values): string
    {
        return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR));
    }

    public function payload(): array
    {
        return [
            ...self::PINS,
            'candidates' => array_values($this->candidates),
            'positions' => array_values($this->positions),
        ];
    }

    public function evidence(object $case): array
    {
        $candidate = $this->candidates[$case->application_id];
        $position = $this->positions[$case->position_id];
        $requirement = $position['constraints'][$case->rule];

        return [
            'position_title' => $position['title'],
            'declared' => $candidate['metadata'][substr($case->evidence_source, strlen('metadata.'))],
            'required' => $case->keyword_index === null ? $requirement : $requirement[$case->keyword_index],
        ];
    }

    /** Accept only a complete Cartesian product. Never persist arbitrary response text. */
    public function validate(array $response): array
    {
        $pairs = $response['pairs'] ?? null;
        $this->check(is_array($pairs) && array_is_list($pairs)
            && count($pairs) === count($this->candidates) * count($this->positions));
        $rows = [];
        foreach ($pairs as $pair) {
            $a = $pair['candidate_id'] ?? null;
            $p = $pair['position_id'] ?? null;
            $this->check(is_string($a) && is_string($p) && isset($this->applications[$a], $this->requirements[$p])
                && ! isset($rows["$a:$p"]) && ($pair['policy_version'] ?? null) === self::PINS['policy_version']
                && ($pair['registry_version'] ?? null) === self::PINS['registry_version']);
            $rules = $this->validateRules($pair['rules'] ?? null, $this->positions[$p]['constraints']);
            $primary = collect($rules)->firstWhere('state', 'ineligible') ?? collect($rules)->firstWhere('state', 'needs_review');
            $this->check(($pair['state'] ?? null) === ($primary['state'] ?? 'eligible')
                && array_key_exists('primary_reason', $pair) && $pair['primary_reason'] === ($primary['rule'] ?? null));
            $rows["$a:$p"] = [
                'application_id' => (int) $a, 'position_id' => (int) $p,
                'fingerprint' => self::digest([$this->applications[$a], $this->requirements[$p], $rules]),
                'state' => $pair['state'], 'primary_reason' => $pair['primary_reason'],
                'rules' => json_encode($rules, JSON_THROW_ON_ERROR),
            ];
        }

        return $rows;
    }

    private function validateRules(mixed $rules, array $constraints): array
    {
        $expected = [];
        foreach (self::RULES as $code => $_) {
            $value = $constraints[$code];
            if ($code === 'must_have_keywords') {
                foreach (array_keys($value) as $index) {
                    $expected[] = [$code, $index];
                }
            } elseif ($value !== null && $value !== false && $value !== []) {
                $expected[] = [$code, null];
            }
        }
        $this->check(is_array($rules) && array_is_list($rules) && count($rules) === count($expected));
        $validated = [];
        foreach ($expected as $i => [$code, $index]) {
            [$sources, $method, $reason] = self::RULES[$code];
            $rule = $rules[$i];
            $state = $rule['state'] ?? null;
            $concept = $rule['concept_id'] ?? null;
            $this->check(($rule['rule'] ?? null) === $code && ($rule['keyword_index'] ?? null) === $index
                && ($rule['match_method'] ?? null) === $method
                && in_array($rule['evidence_source'] ?? null, array_map(fn ($s) => 'metadata.'.$s, $sources), true)
                && match ($state) {
                    'eligible' => ($rule['reason'] ?? null) === 'matched',
                    'ineligible' => $method !== 'registry' && ($rule['reason'] ?? null) === $reason,
                    'needs_review' => in_array($rule['reason'] ?? null, [
                        'missing_or_invalid', 'conflicting_evidence', ...($method === 'registry' ? [$reason] : []),
                    ], true),
                    default => false,
                });
            if ($method === 'registry' && $state === 'eligible') {
                $domain = $code === 'required_majors' ? 'major' : 'skill';
                $this->check(is_string($concept) && preg_match("/^$domain\\.[a-z0-9_-]{1,64}$/D", $concept));
            } else {
                $this->check($concept === null);
            }
            $validated[] = [
                'rule' => $code, 'keyword_index' => $index, 'state' => $state,
                'evidence_source' => $rule['evidence_source'], 'match_method' => $method,
                'concept_id' => $concept, 'reason' => $rule['reason'],
            ];
        }

        return $validated;
    }

    private function check(bool $valid): void
    {
        if (! $valid) {
            throw new AllocationProblem('invalid_response');
        }
    }
}
