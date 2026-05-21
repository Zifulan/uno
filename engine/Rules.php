<?php
require_once __DIR__ . '/Card.php';

class Rules {
    /**
     * Can $card be played on top of $topCard given the active $currentColor?
     * Wild cards are always playable (WD4 restriction checked separately).
     */
    public static function isPlayable(Card $card, Card $topCard, string $currentColor): bool {
        if ($card->isWild()) {
            return true;
        }

        // Same color
        if ($card->color === $currentColor) {
            return true;
        }

        // Same type/symbol (skip-on-skip, reverse-on-reverse, draw_two-on-draw_two)
        if ($card->type === $topCard->type) {
            // For number cards, also require matching value
            if ($card->type === 'number') {
                return $card->value === $topCard->value;
            }
            return true;
        }

        // Same number value
        if ($card->type === 'number' && $topCard->type === 'number' && $card->value === $topCard->value) {
            return true;
        }

        return false;
    }

    /**
     * Check Wild Draw Four legality: player may only play it if they have
     * NO card matching the current active color.
     *
     * @param Card[] $hand
     */
    public static function canPlayWildDrawFour(array $hand, string $currentColor): bool {
        foreach ($hand as $c) {
            if (!$c->isWild() && $c->color === $currentColor) {
                return false;
            }
        }
        return true;
    }

    /**
     * Get valid playable card IDs from a hand.
     *
     * @param Card[] $hand
     * @return string[]  card IDs
     */
    public static function getPlayableCardIds(array $hand, Card $topCard, string $currentColor, bool $allowWD4): array {
        $ids = [];
        foreach ($hand as $card) {
            if ($card->type === 'wild_draw_four' && !$allowWD4) {
                continue;
            }
            if (self::isPlayable($card, $topCard, $currentColor)) {
                $ids[] = $card->id;
            }
        }
        return $ids;
    }

    /**
     * Apply the effect of a played card and return a delta array:
     *   skip       => how many extra turns to skip (1)
     *   reverse    => direction flip
     *   draw_two   => next player draws 2
     *   wild_draw_four => next player draws 4
     */
    public static function cardEffect(Card $card, int $playerCount): array {
        return match ($card->type) {
            'skip'           => ['skip' => 1],
            'reverse'        => $playerCount === 2
                                    ? ['skip' => 1]           // acts like skip with 2 players
                                    : ['reverse' => true],
            'draw_two'       => ['draw' => 2, 'skip' => 1],
            'wild_draw_four' => ['draw' => 4, 'skip' => 1],
            default          => [],
        };
    }

    /**
     * Tally points from a list of hands (cards remaining for losers).
     *
     * @param Card[][] $hands  keyed by player_id
     * @return int[]           keyed by player_id
     */
    public static function tallyPoints(array $hands): array {
        $points = [];
        foreach ($hands as $playerId => $hand) {
            $total = 0;
            foreach ($hand as $card) {
                $total += $card->pointValue();
            }
            $points[$playerId] = $total;
        }
        return $points;
    }
}
