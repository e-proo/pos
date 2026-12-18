<?php

namespace App\Libraries;

use InvalidArgumentException;

final class CollectionFollowupInput
{
    // Keep this key outside the customers_* prefix used by the legacy module access gate.
    public const PERMISSION = 'collection_followup_edit';
    public const CHANNELS = ['phone', 'in_person', 'whatsapp', 'other'];
    public const OUTCOMES = ['reached', 'not_reached', 'promised', 'disputed', 'other'];

    public static function parse(array $input, string $today): array
    {
        $action = $input['action'] ?? null;
        $revision = $input['revision'] ?? null;
        if (!in_array($action, ['record', 'revise', 'close'], true)
            || !is_string($revision) || !preg_match('/\A(?:0|[1-9][0-9]{0,8})\z/', $revision)) {
            throw new InvalidArgumentException('Invalid follow-up action or version.');
        }

        $reason = self::text($input['reason'] ?? '', 250);
        if ($action !== 'record' && $reason === '') {
            throw new InvalidArgumentException('A correction or closure requires a reason.');
        }
        if ($action === 'close') {
            return ['action' => $action, 'revision' => (int) $revision, 'reason' => $reason, 'fields' => []];
        }

        $channel = $input['channel'] ?? null;
        $outcome = $input['outcome'] ?? null;
        if (!in_array($channel, self::CHANNELS, true) || !in_array($outcome, self::OUTCOMES, true)) {
            throw new InvalidArgumentException('Invalid collection channel or outcome.');
        }

        $amount = self::text($input['promise_amount'] ?? '', 16);
        if ($amount !== '' && (!preg_match('/\A[0-9]{1,13}(?:\.[0-9]{1,2})?\z/', $amount)
            || bccomp($amount, '0', 2) <= 0)) {
            throw new InvalidArgumentException('Invalid promise amount.');
        }

        // Corrections may retain a date that became overdue after the initial contact.
        $earliest = $action === 'record' ? $today : null;
        return [
            'action' => $action,
            'revision' => (int) $revision,
            'reason' => $reason,
            'fields' => [
                'channel' => $channel,
                'outcome' => $outcome,
                'note' => self::text($input['note'] ?? '', 1000),
                'next_on' => ReceivableDueDate::parse($input['next_on'] ?? null, $earliest),
                'promise_on' => ReceivableDueDate::parse($input['promise_on'] ?? null, $earliest),
                'promise_amount' => $amount === '' ? null : bcadd($amount, '0', 2),
            ],
        ];
    }

    private static function text(mixed $value, int $max): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > $max
            || str_contains($value, "\0")) {
            throw new InvalidArgumentException('Invalid follow-up text.');
        }

        return trim($value);
    }
}
