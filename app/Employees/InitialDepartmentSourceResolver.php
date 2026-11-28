<?php

namespace App\Employees;

use App\Organization\Legacy\ProedgeLegacyDepartmentSource;

/**
 * Which legacy "current department" source feeds the initial department
 * import of a company. Only Pro-edge (catalog 24) is configured.
 */
class InitialDepartmentSourceResolver
{
    public const PROEDGE_COMPANY_ID = '01M4KG2364VXPYVZCM7HZTGPB1';

    /**
     * @return array{source_system: string, legacy: array<string, ?string>, confirmation_required: list<string>}|null
     */
    public function forCompany(string $companyId): ?array
    {
        if ($companyId !== self::PROEDGE_COMPANY_ID) {
            return null;
        }

        return [
            'source_system' => 'legacy_proedge',
            'legacy' => (new ProedgeLegacyDepartmentSource(dirname(base_path())))->read()['employee_departments'],
            // Legacy department 1 (Human Resources) needs an explicit HR include decision (M4-B3H).
            'confirmation_required' => ['1'],
        ];
    }
}
