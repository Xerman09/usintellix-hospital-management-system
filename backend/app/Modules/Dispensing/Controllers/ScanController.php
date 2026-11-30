<?php

namespace App\Modules\Dispensing\Controllers;

use App\Core\AuditLogger;
use App\Core\Cache;
use App\Core\Channel;
use App\Core\Controller;
use App\Core\Request;
use App\Core\Session;
use App\Modules\Dispensing\Services\ScanLookupService;

/**
 * Pharmacy > Dispensing: resolving scanned codes.
 *
 * All three are reads, and all three answer 200 with found = true/false. A code
 * that matches nothing is a normal outcome at a counter -- someone scanned the
 * shelf label instead of the pack -- not a failed request, and a 404 would make
 * the tablet show an error banner for it.
 */
class ScanController extends Controller
{
    private ScanLookupService $service;

    public function __construct()
    {
        $this->service = new ScanLookupService();
    }

    /** Query: code (an Rx number) */
    public function rx(): void
    {
        $request = new Request();
        $result = $this->service->rx((string) $request->input('code', ''));

        $this->success($result, $result['message']);
    }

    /**
     * Patient lookups one user may make in PATIENT_WINDOW_SECONDS. A counter
     * scans one wristband per dispensing, so this is far above real use, and
     * far below what walking PAT-000001, PAT-000002, ... needs.
     */
    private const PATIENT_LOOKUPS_PER_WINDOW = 60;

    private const PATIENT_WINDOW_SECONDS = 600;

    /**
     * Query: code (a patient number), expected_patient_id?
     *
     * This returns a patient's name, sex and age for any patient number, and
     * patient numbers are sequential. It used to do so with no PHI-access
     * audit (unlike opening the prescription) and no limit, so a dispensing
     * account could list the hospital's patients unseen. Every match is now
     * audited against the patient, and lookups are limited per user.
     */
    public function patient(): void
    {
        $request = new Request();
        $expected = (int) $request->input('expected_patient_id', 0);
        $user = Session::get('user');
        $userId = (int) ($user['id'] ?? 0);

        if (!$this->allowPatientLookup($userId)) {
            $this->error('Too many patient look-ups in a short time. Wait a few minutes and try again.', 429);
            return;
        }

        $result = $this->service->patient(
            (string) $request->input('code', ''),
            $expected > 0 ? $expected : null
        );

        if (!empty($result['found']) && !empty($result['patient']['id'])) {
            AuditLogger::log(
                AuditLogger::CATEGORY_CHART,
                AuditLogger::ACTION_CHART_VIEW,
                'Looked up patient ' . ($result['patient']['patient_no'] ?? '') . ' by wristband/ID scan'
                    . ($expected > 0 ? ($result['matches_expected'] === false ? ' (did NOT match the prescription)' : ' to confirm a prescription') : ' with no prescription to match')
                    . ' (' . Channel::describe() . ').',
                (int) $result['patient']['id'],
                $userId ?: null,
                $user['role'] ?? null
            );
        }

        $this->success($result, $result['message']);
    }

    /** Count this lookup against the user's window; false once it is used up. */
    private function allowPatientLookup(int $userId): bool
    {
        $key = 'scan_patient_' . ($userId ?: 'anon');
        $now = time();
        $entry = Cache::get($key);

        if (!is_array($entry) || (int) ($entry['started'] ?? 0) + self::PATIENT_WINDOW_SECONDS <= $now) {
            $entry = ['started' => $now, 'count' => 0];
        }

        if ((int) $entry['count'] >= self::PATIENT_LOOKUPS_PER_WINDOW) {
            return false;
        }

        $entry['count'] = (int) $entry['count'] + 1;
        Cache::set($key, $entry, max(1, (int) $entry['started'] + self::PATIENT_WINDOW_SECONDS - $now));

        return true;
    }

    /** Query: code (a pack barcode or lot number), expected_drug_id?, warehouse_id? */
    public function lot(): void
    {
        $request = new Request();
        $expectedDrug = (int) $request->input('expected_drug_id', 0);
        $warehouse = (int) $request->input('warehouse_id', 0);

        $result = $this->service->lot(
            (string) $request->input('code', ''),
            $expectedDrug > 0 ? $expectedDrug : null,
            $warehouse > 0 ? $warehouse : null
        );

        $this->success($result, $result['message']);
    }
}
