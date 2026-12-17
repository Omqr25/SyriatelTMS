<?php

return [
    'applications_pending' => 'Wait for all pending CVs to finish processing before generating placements.',
    'lock_inputs_changed' => 'The applicant or position changed. Review the placement and try again.',
    'override_required' => 'Review this exception and provide a reason before locking.',
    'service_unavailable' => 'The matching service is temporarily unavailable. Try again later.',
    'invalid_response' => 'The matching service returned incomplete placement data.',
    'embedding_version_mismatch' => 'Applicant and position embeddings use a different model. Reindex them with the current model.',
    'queued' => 'Placement generation was queued.',
    'matching_disabled' => 'The matching service is disabled.',
    'program_archived' => 'This training cycle is archived.',
    'run_in_progress' => 'This training cycle already has a placement run in progress.',
    'no_completed_applications' => 'No applications in this cycle have a completed CV extraction.',
    'no_positions' => 'Add a training position before generating placements.',
    'positions_not_ready' => 'Wait for all position embeddings to finish or retry the failed ones.',
    'application_not_ready' => 'This application needs a completed CV extraction before it can be locked.',
    'position_not_ready' => 'This position needs a completed embedding before it can be locked.',
    'lock_capacity' => 'This position has no remaining seats for locked placements.',
    'notification_title' => 'Placement run ready',
    'notification_description' => 'Review the proposed placements in the HR dashboard.',
];
