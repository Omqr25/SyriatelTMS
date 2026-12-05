<?php

namespace App\Enums;

enum SurveyParticipationStatus: string
{
    case PENDING = 'pending';
    case DRAFT = 'draft';
    case SUBMITTED = 'submitted';
    case EXCLUDED = 'excluded';
}
