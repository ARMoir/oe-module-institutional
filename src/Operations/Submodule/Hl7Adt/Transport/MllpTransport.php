<?php

/**
 * src/Operations/Submodule/Hl7Adt/Transport/MllpTransport.php
 *
 * Part of the oe-module-institutional module.
 *
 * @package   Institutional
 * @link      https://www.opensourcedemr.com
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   GNU General Public License 3
 */

namespace OpenEMR\Modules\Institutional\Operations\Submodule\Hl7Adt\Transport;

/**
 * MLLP (Minimal Lower Layer Protocol) transport.
 *
 * MLLP framing:
 *   0x0B  <HL7 message bytes>  0x1C 0x0D
 *
 * Used by Mirth Connect, Rhapsody, Ensemble, Azure Health Data Services,
 * and virtually all hospital integration engines on the wire.
 */
final class MllpTransport
{
    private const START_BLOCK = "\x0B";
    private const END_BLOCK   = "\x1C\x0D";

    private string $host;
    private int    $port;
    private int    $timeoutSec;

    public function __construct(
        string $host        = '127.0.0.1',
        int    $port        = 2575,
        int    $timeoutSec  = 5
    ) {
        $this->host       = $host;
        $this->port       = $port;
        $this->timeoutSec = $timeoutSec;
    }

    /**
     * Send an HL7 message over MLLP.
     * Returns the ACK message string, or throws on failure.
     *
     * @throws \RuntimeException on connection or send failure
     */
    public function send(string $hl7Message): string
    {
        $socket = @fsockopen(
            $this->host,
            $this->port,
            $errno,
            $errstr,
            $this->timeoutSec
        );

        if ($socket === false) {
            throw new \RuntimeException(
                "MLLP connect failed [{$this->host}:{$this->port}]: {$errstr} ({$errno})"
            );
        }

        stream_set_timeout($socket, $this->timeoutSec);

        // Wrap in MLLP framing and send
        $framed = self::START_BLOCK . $hl7Message . self::END_BLOCK;
        $written = fwrite($socket, $framed);

        if ($written === false || $written < strlen($framed)) {
            fclose($socket);
            throw new \RuntimeException("MLLP write failed: only {$written} of " . strlen($framed) . " bytes sent");
        }

        // Read ACK response
        $ack = '';
        while (!feof($socket)) {
            $chunk = fread($socket, 4096);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $ack .= $chunk;
            // Stop reading after MLLP end block
            if (str_contains($ack, self::END_BLOCK)) {
                break;
            }
        }

        fclose($socket);

        // Remove the exact frame delimiters, not a character mask.
        // The final CR inside the HL7 payload terminates its last segment.
        if (!str_starts_with($ack, self::START_BLOCK) ||
            !str_ends_with($ack, self::END_BLOCK)) {
            throw new \RuntimeException('Incomplete or invalid MLLP acknowledgment frame.');
        }

        return substr($ack, strlen(self::START_BLOCK), -strlen(self::END_BLOCK));
    }

    /**
     * Validate an HL7 ACK response.
     * Returns true if AA (Application Accept), false on AE/AR.
     */
    public static function isAcknowledged(string $ack, ?string $expectedControlId = null): bool
    {
        foreach (explode("\r", $ack) as $segment) {
            $fields = explode('|', $segment);
            if (($fields[0] ?? '') !== 'MSA') {
                continue;
            }
            return ($fields[1] ?? '') === 'AA' &&
                ($expectedControlId === null ||
                    ($expectedControlId !== '' && ($fields[2] ?? '') === $expectedControlId));
        }
        return false;
    }
}



