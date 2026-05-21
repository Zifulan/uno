<?php
require_once __DIR__ . '/Card.php';
require_once __DIR__ . '/Deck.php';

class Player {
    public int    $id;
    public int    $roomId;
    public string $sessionId;
    public string $displayName;
    public int    $seatOrder;
    public int    $score;
    public bool   $isHost;
    public string $lastSeenAt;
    public bool   $isAfk;
    /** @var Card[] */
    public array  $hand;

    public function __construct(array $row, array $hand = []) {
        $this->id          = (int)$row['id'];
        $this->roomId      = (int)$row['room_id'];
        $this->sessionId   = $row['session_id'];
        $this->displayName = $row['display_name'];
        $this->seatOrder   = (int)$row['seat_order'];
        $this->score       = (int)$row['score'];
        $this->isHost      = (bool)$row['is_host'];
        $this->lastSeenAt  = $row['last_seen_at'];
        $this->isAfk       = (bool)$row['is_afk'];
        $this->hand        = $hand;
    }

    public function cardCount(): int {
        return count($this->hand);
    }

    /** Return a public summary (no hand cards). */
    public function toPublicArray(): array {
        return [
            'id'         => $this->id,
            'name'       => $this->displayName,
            'card_count' => $this->cardCount(),
            'score'      => $this->score,
            'is_host'    => $this->isHost,
            'is_afk'     => $this->isAfk,
            'seat_order' => $this->seatOrder,
        ];
    }

    /** Return hand as an array of card arrays (for the owning player only). */
    public function handToArray(): array {
        return array_values(array_map(fn(Card $c) => $c->toArray(), $this->hand));
    }
}
