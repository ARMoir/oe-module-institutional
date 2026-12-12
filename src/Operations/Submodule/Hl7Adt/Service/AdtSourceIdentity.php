<?php
/**
 * Resolve explicitly overridable ADT source identifiers.
 * @author Alex Moir
 * @license GNU General Public License 3
 */
declare(strict_types=1);
namespace OpenEMR\Modules\Institutional\Operations\Submodule\Hl7Adt\Service;

final class AdtSourceIdentity
{
    /** @return array{sender:string,authority:string,oid:string,fallback:bool} */
    public static function resolve(array $settings, array $facility): array
    {
        $native = trim((string)($facility['facility_code'] ?? ''));
        if ($native === '') {
            $native = trim((string)($facility['name'] ?? ''));
        }
        $sender = trim((string)($settings['hl7_sending_facility'] ?? ''));
        $authority = trim((string)($settings['hl7_assigning_authority'] ?? ''));
        $oid = trim((string)($settings['hl7_assigning_authority_oid'] ?? ''));
        if (!self::validOid($oid)) {
            throw new \InvalidArgumentException('Invalid HL7 assigning authority OID');
        }
        return [
            'sender' => $sender !== '' ? $sender : ($native !== '' ? $native : 'OPENEMR'),
            'authority' => $authority !== '' ? $authority : ($native !== '' ? $native : 'OPENEMR'),
            'oid' => $oid,
            'fallback' => $authority === '' && $native === '',
        ];
    }

    public static function validOid(string $oid): bool
    {
        return $oid === '' || preg_match('/^(?:(?:0|1)\.(?:[0-9]|[1-3][0-9])|2\.(?:0|[1-9][0-9]*))(?:\.(?:0|[1-9][0-9]*))*$/D', $oid) === 1;
    }
}
