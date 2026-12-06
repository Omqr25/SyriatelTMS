<?php

namespace App\Enums;

enum TrainingProgramPhase: string
{
    case Upcoming = 'upcoming';
    case RegistrationOpen = 'registration_open';
    case RegistrationClosed = 'registration_closed';
    case InProgress = 'in_progress';
    case Completed = 'completed';
}
