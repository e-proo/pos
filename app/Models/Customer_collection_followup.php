<?php

namespace App\Models;

use CodeIgniter\Model;
use DomainException;
use RuntimeException;
use Throwable;

class Customer_collection_followup extends Model
{
    protected $table = 'customer_collection_followups';
    protected $primaryKey = 'customer_id';
    public const PAGE_SIZE = 20;
    private const EVENTS = 'customer_collection_followup_events';

    public function current(int $customerId): ?array
    {
        return $this->db->table($this->table)->where('customer_id', $customerId)->get()->getRowArray();
    }

    public function history(int $customerId, int $page): array
    {
        return $this->db->table(self::EVENTS)->where('customer_id', $customerId)->orderBy('revision', 'DESC')
            ->get(self::PAGE_SIZE + 1, ($page - 1) * self::PAGE_SIZE)->getResultArray();
    }

    public function saveEvent(int $customerId, int $actor, string $actorName, array $event, string $now): void
    {
        if (!$this->db->transBegin()) {
            throw new RuntimeException('Could not start collection follow-up transaction.');
        }
        try {
            // Lock the parent even before the first follow-up exists.
            $customers = $this->db->protectIdentifiers($this->db->prefixTable('customers'));
            $locked = $this->db->query("SELECT person_id FROM {$customers} WHERE person_id = ? FOR UPDATE", [$customerId]);
            if ($locked->getRowArray() === null) {
                throw new DomainException('Customer is no longer available.');
            }

            $current = $this->current($customerId);
            $revision = (int) ($current['revision'] ?? 0);
            $action = $event['action'];
            if ($revision !== $event['revision'] || ($action !== 'record' && ($current === null || (int) $current['closed'] === 1))) {
                throw new DomainException('The current collection follow-up has changed.');
            }

            $next = match ($action) {
                'record' => $event['fields'] + ['contact_at' => $now, 'contact_employee_id' => $actor, 'closed' => 0],
                'revise' => $event['fields'] + $current,
                'close' => ['closed' => 1] + $current,
                default => throw new DomainException('Unknown follow-up action.'),
            };
            $next['customer_id'] = $customerId;
            $next['revision'] = $revision + 1;

            $builder = $this->db->table($this->table);
            $saved = $current === null
                ? $builder->insert($next)
                : $builder->where('customer_id', $customerId)->update($next);
            if (!$saved || !$this->db->table(self::EVENTS)->insert([
                'customer_id' => $customerId,
                'revision' => $next['revision'],
                'actor_id' => $actor,
                'actor_name' => mb_substr($actorName, 0, 255),
                'event_type' => $action,
                'reason' => $event['reason'],
                'changed_at' => $now,
                'snapshot' => json_encode($next, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ]) || !$this->db->transStatus() || !$this->db->transCommit()) {
                throw new RuntimeException('Could not record collection follow-up and history.');
            }
        } catch (Throwable $error) {
            $this->db->transRollback();
            throw $error;
        }
    }
}
