<?php

declare(strict_types=1);

namespace App\Domains\Maintenance\Enums;

/**
 * WF-09's report categories (data-dictionary §8.1). Also enforced by the
 * DB CHECK/trigger on maintenance_requests.category.
 */
enum MaintenanceCategory: string
{
    case Plumbing = 'plumbing';
    case Electrical = 'electrical';
    case Appliance = 'appliance';
    case Structural = 'structural';
    case Furniture = 'furniture';
    case Other = 'other';
}
