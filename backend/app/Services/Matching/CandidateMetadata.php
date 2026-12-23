<?php

namespace App\Services\Matching;

use App\Enums\City;
use App\Enums\YearOfStudy;
use App\Models\Application;

final class CandidateMetadata
{
    public static function vectorFingerprint(Application $application): string
    {
        $metadata = self::for($application);
        $parsed = $application->cv_structured_data;
        // MySQL may reorder keys when it stores JSON.
        ksort($parsed);

        return AssessmentBatch::digest([array_intersect_key($metadata, array_flip([
            'program', 'field', 'major', 'year_of_study', 'technical_skills', 'additional_info',
        ])), $parsed]);
    }

    public static function allocationPayload(Application $application, bool $individual = false): array
    {
        return [
            'candidate_id' => (string) $application->id,
            'metadata' => self::for($application, $individual),
            'parsed_cv' => $application->cv_structured_data,
            'vectors' => $application->cv_embeddings,
        ];
    }

    public static function for(Application $application, bool $individual = false): array
    {
        $fields = $application->getAttributes();
        $privateValues = array_intersect_key($fields, array_flip([
            'full_name', 'national_id_number', 'email', 'phone_number', 'home_address',
        ]));
        $city = City::tryFrom((string) ($fields['city'] ?? ''))?->value;
        if ($city !== null && strcasecmp(trim($privateValues['home_address'] ?? ''), $city) === 0) {
            unset($privateValues['home_address']);
        }
        $commitment = $fields['commitment'] ?? null;
        $gpa = $fields['gpa'] ?? null;
        $skills = self::scrub($fields['technical_skills'] ?? '', $privateValues);

        return [
            'candidate_id' => (string) $application->getKey(),
            'city' => $city,
            'gpa' => is_numeric($gpa) && $gpa >= 0 && $gpa <= 100 ? (float) $gpa : null,
            'year_of_study' => match ($fields['year_of_study'] ?? null) {
                YearOfStudy::FIRST->value => 1,
                YearOfStudy::SECOND->value => 2,
                YearOfStudy::THIRD->value => 3,
                YearOfStudy::FOURTH->value => 4,
                YearOfStudy::FINAL_YEAR->value => 5,
                YearOfStudy::GRADUATED->value => 6,
                default => null,
            },
            'full_time_commitment' => $individual || config('services.matching.shadow_enabled') === true
                ? match ($commitment) {
                    true, 1, '1' => true,
                    false, 0, '0' => false,
                    default => null,
                }
                : filter_var($commitment ?? false, FILTER_VALIDATE_BOOL),
            'program' => self::scrub($fields['university'] ?? '', $privateValues),
            'field' => self::scrub($fields['field_of_study'] ?? '', $privateValues),
            'major' => self::scrub($fields['academic_major'] ?? '', $privateValues),
            'technical_skills' => array_values(array_unique(preg_split(
                '/\s*[,،;؛\r\n]+\s*/u',
                $skills,
                flags: PREG_SPLIT_NO_EMPTY,
            ) ?: [])),
            'additional_info' => self::scrub($fields['additional_info'] ?? '', $privateValues),
        ];
    }

    private static function scrub(string $text, array $privateValues): string
    {
        $patterns = [
            '~[\p{L}\p{N}._%+-]+@[\p{L}\p{N}.-]+\.[\p{L}]{2,}~u',
            '~\b(?:https?://|ftp://|www\.)[^\s<>()\[\]{}]+~iu',
            '~\b(?!(?:(?:asp|vb|ml|paint)\.net|(?:socket|draw|swagger)\.io)\b(?!/))'
                .'(?:[\p{L}\p{N}][\p{L}\p{N}-]*\.)+(?:com\.sy|com|org|net|edu|gov|io|co|me|info|dev|app|sy)\b'
                .'(?:/[^\s<>()\[\]{}]*)?~iu',
            '~(?<!\p{N})(?:\+|00)?\p{Nd}{7,15}(?!\p{N})~u',
            '~(?<!\w)(?:(?:\+|00)\h?\p{Nd}{1,3}[\h().-]+)?'
                .'\(?\p{Nd}{2,4}\)?[\h.-]+\p{Nd}{3,4}[\h.-]+\p{Nd}{3,4}(?!\w)~u',
            '~(?<!\w)(?:\+|00)?\(?\p{Nd}{1,4}\)?[\h().-]+\p{Nd}{6,11}(?!\w)~u',
        ];
        foreach ($privateValues as $value) {
            $value = trim((string) $value);
            if ($value !== '') {
                $patterns[] = '~(?<![\p{L}\p{N}])'.preg_quote($value, '~').'(?![\p{L}\p{N}])~iu';
            }
        }

        return trim(preg_replace($patterns, ' ', $text) ?? '');
    }
}
