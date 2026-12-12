<?php
/** @author Alex Moir */
declare(strict_types=1);
namespace OpenEMR\Modules\Institutional\Operations\Submodule\Hl7Adt\Service;

use OpenEMR\Modules\Institutional\Core\Repository\EpisodeRepository;

final class PendingEventService
{
    public function __construct(private readonly AdtNotificationService $adt) {}

    // Only a saved, uncompleted plan is a pending event. Re-saving notes
    // is not another clinical transition. A departure is not cancellation.
    public static function dispositionEvents(?array $before, array $after): array
    {
        if (!empty($after['depart_datetime'])) {
            return [];
        }
        $kind = static function (?array $row): ?string {
            if (!$row || !empty($row['depart_datetime'])) {
                return null;
            }
            return match (strtoupper((string)($row['disposition_code'] ?? ''))) {
                'ADMIT' => 'A14',
                'DISCHARGE','DISCHARGE_HOME','SNF','REHAB','HOSPICE' => 'A16',
                default => null,
            };
        };
        $old = $kind($before);
        $new = $kind($after);
        if ($old === $new) {
            return [];
        }
        $events = [];
        if ($old !== null) {
            $events[] = [$old === 'A14' ? 'A27' : 'A25', []];
        }
        if ($new !== null) {
            $events[] = [$new, ['event_datetime'=>$after['decision_datetime'] ?? null,'event_operator_id'=>$after['updated_by_user_id']??null]];
        }
        return $events;
    }

    public static function transferEvents(?array $before, array $after): array
    {
        $pending = static fn(?array $row): bool => $row !== null &&
            ($row['transfer_type'] ?? '') === 'TRANSFER' &&
            in_array($row['status'] ?? '', ['PENDING','ACCEPTED'], true) &&
            trim((string)($row['receiving_name'] ?? '')) !== '';
        $old = $pending($before);
        $new = $pending($after);
        $oldTarget = trim((string)($before['receiving_name'] ?? ''));
        $newTarget = trim((string)($after['receiving_name'] ?? ''));
        $events = [];
        if ($old && (in_array($after['status'] ?? '', ['CANCELLED','DECLINED'], true) ||
            ($new && $oldTarget !== $newTarget))) {
            $events[] = ['A26',['pending_facility'=>$oldTarget]];
        }
        if ($new && (!$old || $oldTarget !== $newTarget)) {
            $events[] = ['A15',['pending_facility'=>$newTarget,'event_datetime'=>$after['requested_datetime'] ?? null,'event_operator_id'=>$after['updated_by_user_id']??null]];
        }
        return $events;
    }

    public function emit(int $episodeId, int $facilityId, array $events): void
    {
        if (!$events) {
            return;
        }
        try {
            $episode = (new EpisodeRepository())->fetchOne($episodeId);
            if (!$episode || $episode['status'] !== 'ACTIVE' || (int)$episode['facility_id'] !== $facilityId) {
                return;
            }
            foreach ($events as [$event,$fields]) {
                $this->adt->notifyPending($event, array_replace($episode,$fields), $facilityId);
            }
        } catch (\Throwable) {
            error_log('Institutional: pending ADT notification failed.');
        }
    }
}
