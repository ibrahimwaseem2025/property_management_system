<?php

return [
    'created' => 'Branch ":name" created.',
    'updated' => 'Branch updated.',
    'deleted' => 'Branch deleted.',
    'archived' => 'Branch ":name" archived.',
    'activated' => 'Branch activated.',
    'staff_assigned' => 'Staff member added to ":name".',
    'staff_removed' => 'Staff member removed from ":name".',
    'manager_set' => 'Branch manager updated.',
    'manager_cleared' => 'Branch manager removed.',
    // Shown when someone tries to unassign the staff member who is currently
    // the branch manager — reassign the manager first.
    'manager_remove_first' => 'This member is the branch manager. Reassign the manager before removing them from the branch.',
    // Duplicate staff assignment on the same branch.
    'already_assigned' => 'This member is already assigned to this branch.',
    // Branch location coverage (branch_service_areas) flash messages.
    'service_area_attached' => 'Island coverage added to ":name".',
    'service_area_removed' => 'Island coverage removed from ":name".',
    'service_area_already_covered' => 'This island is already covered by this branch.',
];
