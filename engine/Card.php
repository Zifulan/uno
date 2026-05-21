<?php

class Card {
    public readonly string $id;
    public readonly string $color;  // red/green/blue/yellow/wild
    public readonly string $type;   // number/skip/reverse/draw_two/wild/wild_draw_four
    public readonly ?int   $value;  // 0-9 for number cards, null otherwise

    public function __construct(string $color, string $type, ?int $value = null, ?string $id = null) {
        $this->id    = $id ?? self::generateId();
        $this->color = $color;
        $this->type  = $type;
        $this->value = $value;
    }

    private static function generateId(): string {
        return bin2hex(random_bytes(8));
    }

    public function toArray(): array {
        return [
            'id'    => $this->id,
            'color' => $this->color,
            'type'  => $this->type,
            'value' => $this->value,
        ];
    }

    public static function fromArray(array $data): self {
        return new self(
            $data['color'],
            $data['type'],
            $data['value'] ?? null,
            $data['id'] ?? null
        );
    }

    public function isWild(): bool {
        return $this->color === 'wild';
    }

    public function isAction(): bool {
        return in_array($this->type, ['skip', 'reverse', 'draw_two', 'wild', 'wild_draw_four'], true);
    }

    public function pointValue(): int {
        return match($this->type) {
            'number'         => $this->value ?? 0,
            'skip',
            'reverse',
            'draw_two'       => 20,
            'wild',
            'wild_draw_four' => 50,
            default          => 0,
        };
    }

    /** Two cards are "identical" for Jump-In: same color AND same type AND same value. */
    public function isIdenticalTo(Card $other): bool {
        return $this->color === $other->color
            && $this->type  === $other->type
            && $this->value === $other->value;
    }
}
