<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The room of a company, or a private conversation of two people (S13;
 * docs/MESSAGES.md). App\Chat\Messages is the only writer.
 */
class ChatConversation extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['last_message_at' => 'datetime'];
    }

    public function isRoom(): bool
    {
        return $this->kind === 'room';
    }

    /** The two people of a private conversation, lowest id first; none for the room. @return list<int> */
    public function pair(): array
    {
        return $this->isRoom() ? [] : array_map('intval', explode(':', (string) $this->pair_key, 2));
    }

    public function has(int $userId): bool
    {
        return in_array($userId, $this->pair(), true);
    }

    /** The other person of a private conversation. */
    public function otherThan(int $userId): ?int
    {
        foreach ($this->pair() as $id) {
            if ($id !== $userId) {
                return $id;
            }
        }

        return null;
    }
}
