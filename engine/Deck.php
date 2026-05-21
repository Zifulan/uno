<?php
require_once __DIR__ . '/Card.php';

class Deck {
    /** Build and return the standard 108-card UNO deck. */
    public static function build(): array {
        $cards = [];
        $colors = ['red', 'green', 'blue', 'yellow'];

        foreach ($colors as $color) {
            // One 0
            $cards[] = new Card($color, 'number', 0);

            // Two each of 1–9
            for ($n = 1; $n <= 9; $n++) {
                $cards[] = new Card($color, 'number', $n);
                $cards[] = new Card($color, 'number', $n);
            }

            // Two each of Skip, Reverse, Draw Two
            for ($i = 0; $i < 2; $i++) {
                $cards[] = new Card($color, 'skip');
                $cards[] = new Card($color, 'reverse');
                $cards[] = new Card($color, 'draw_two');
            }
        }

        // Four Wilds, four Wild Draw Fours
        for ($i = 0; $i < 4; $i++) {
            $cards[] = new Card('wild', 'wild');
            $cards[] = new Card('wild', 'wild_draw_four');
        }

        return $cards;
    }

    /** Fisher-Yates shuffle, returns shuffled array. */
    public static function shuffle(array $cards): array {
        $n = count($cards);
        for ($i = $n - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$cards[$i], $cards[$j]] = [$cards[$j], $cards[$i]];
        }
        return $cards;
    }

    /** Serialize a Card array to a JSON string for DB storage. */
    public static function toJson(array $cards): string {
        return json_encode(array_values(array_map(fn(Card $c) => $c->toArray(), $cards)));
    }

    /** Deserialize a JSON string back to a Card array. */
    public static function fromJson(string $json): array {
        $data = json_decode($json, true) ?? [];
        return array_map(fn(array $d) => Card::fromArray($d), $data);
    }
}
