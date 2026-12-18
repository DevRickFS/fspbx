<?php

namespace App\Services\CallTranscription;

use App\Models\CDR;
use Illuminate\Support\Str;

class AccessibleCdrResolver
{
    public function find(string $xmlCdrUuid, array $columns = ['xml_cdr_uuid', 'domain_uuid', 'extension_uuid', 'record_name', 'record_path']): ?CDR
    {
        if (! Str::isUuid($xmlCdrUuid)) {
            return null;
        }

        $columns = array_values(array_unique(array_merge(
            $columns,
            ['xml_cdr_uuid', 'domain_uuid', 'extension_uuid']
        )));

        $query = CDR::query()
            ->select($columns)
            ->where('xml_cdr_uuid', $xmlCdrUuid);

        if (! userCheckPermission('xml_cdr_domain')) {
            $domainUuid = session('domain_uuid');
            if (empty($domainUuid)) {
                return null;
            }
            $query->where('domain_uuid', $domainUuid);
        }

        $user = auth()->user();
        if ($user && userCheckPermission('xml_cdr_view_self_records') && ! userCheckPermission('xml_cdr_view_all_records')) {
            $extensionUuid = $user->extension_uuid ?? null;
            if (empty($extensionUuid)) {
                return null;
            }
            $query->where('extension_uuid', $extensionUuid);
        }

        return $query->first();
    }
}
