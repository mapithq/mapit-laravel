<?php

namespace App\Repositories;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;

class OrderNoteRepository
{
    private const TABLE = 'order_notes';

    public function __construct(private ConnectionInterface $db) {}

    public function add(int $orderId, string $body): int
    {
        return $this->db->table('order_notes')->insertGetId(['order_id' => $orderId, 'body' => $body]);
    }

    public function forOrder(int $orderId): Collection
    {
        return $this->db->table('order_notes as n')->where('n.order_id', $orderId)->join('orders as o', 'o.id', '=', 'n.order_id')->get();
    }

    public function purge(int $orderId): void
    {
        $query = $this->db->table(self::TABLE)->where('order_id', $orderId);
        $query->delete();
    }

    public function ofOpenOrders(): Collection
    {
        return $this->db->table(static::TABLE)->whereIn('order_id', $this->db->table('orders')->select('id')->where('status', 'open'))->get();
    }

    /** Returned without being run: the caller may read with it or write with it. */
    public function recentQuery(): Builder
    {
        return $this->db->table('order_notes')->latest();
    }

    public function countOrdersWithNotes(): int
    {
        return $this->db->table('orders')->joinSub($this->db->table('order_notes')->select('order_id'), 'n', 'n.order_id', '=', 'orders.id')->count();
    }

    public function ordersWithNotes(): Collection
    {
        return $this->db->table('orders')->whereExists(fn ($query) => $query->from('order_notes')->whereColumn('order_notes.order_id', 'orders.id'))->get();
    }

    public function notesWithOrders(): Collection
    {
        return $this->db->table('order_notes')->straightJoin('orders', 'orders.id', '=', 'order_notes.order_id')->get();
    }
}
