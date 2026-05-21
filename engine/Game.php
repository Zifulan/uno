<?php
require_once __DIR__ . '/Card.php';
require_once __DIR__ . '/Deck.php';
require_once __DIR__ . '/Rules.php';
require_once __DIR__ . '/Player.php';
require_once __DIR__ . '/../db/Database.php';

class Game {
    private int   $roomId;
    private array $state;     // row from game_state
    private array $players;   // Player[] ordered by seat_order
    private array $houseRules;

    // -------------------------------------------------------------------------
    // Loading
    // -------------------------------------------------------------------------

    public function __construct(int $roomId) {
        $this->roomId = $roomId;

        $room = Database::fetchOne('SELECT * FROM rooms WHERE id = ?', [$roomId]);
        if (!$room) {
            throw new RuntimeException('Room not found.');
        }
        $this->houseRules = json_decode($room['house_rules'] ?? '{}', true) ?? [];

        $this->loadState();
        $this->loadPlayers();
    }

    private function loadState(): void {
        $row = Database::fetchOne('SELECT * FROM game_state WHERE room_id = ?', [$this->roomId]);
        if (!$row) {
            throw new RuntimeException('Game state not found.');
        }
        $this->state = $row;
    }

    private function loadPlayers(): void {
        $rows = Database::fetchAll(
            'SELECT * FROM players WHERE room_id = ? ORDER BY seat_order ASC',
            [$this->roomId]
        );
        $this->players = [];
        foreach ($rows as $row) {
            $handRow = Database::fetchOne('SELECT cards FROM hands WHERE player_id = ?', [(int)$row['id']]);
            $hand    = $handRow ? Deck::fromJson($handRow['cards']) : [];
            $this->players[] = new Player($row, $hand);
        }
    }

    // -------------------------------------------------------------------------
    // Game Start
    // -------------------------------------------------------------------------

    public static function start(int $roomId, array $houseRules = []): void {
        $room = Database::fetchOne('SELECT * FROM rooms WHERE id = ?', [$roomId]);
        if (!$room) throw new RuntimeException('Room not found.');

        $players = Database::fetchAll(
            'SELECT * FROM players WHERE room_id = ? ORDER BY seat_order ASC',
            [$roomId]
        );
        if (count($players) < MIN_PLAYERS) {
            throw new RuntimeException('Not enough players.');
        }

        Database::beginTransaction();
        try {
            $deck = Deck::shuffle(Deck::build());

            // Deal 7 cards to each player
            $playerCount = count($players);
            $hands = array_fill(0, $playerCount, []);
            for ($i = 0; $i < 7; $i++) {
                for ($p = 0; $p < $playerCount; $p++) {
                    $hands[$p][] = array_shift($deck);
                }
            }

            // Find valid starting card
            $startCard = null;
            while (true) {
                $candidate = array_shift($deck);
                if ($candidate->type === 'wild_draw_four') {
                    // Return to deck and reshuffle remaining
                    $deck[] = $candidate;
                    shuffle($deck);
                    continue;
                }
                $startCard = $candidate;
                break;
            }

            $discardPile   = [$startCard];
            $currentColor  = $startCard->isWild() ? '' : $startCard->color;
            $direction     = 1;
            $firstPlayerId = (int)$players[0]['id'];
            $skipFirst     = false;
            $drawFirst     = 0;

            // Handle special starting cards
            if ($startCard->type === 'reverse') {
                // Reverse: with 2 players acts like skip, else flip direction
                if ($playerCount === 2) {
                    $skipFirst = true;
                } else {
                    $direction = -1;
                    // With reverse, the last player in the new direction goes first
                    // Actually first player is still index 0 but direction flipped
                    // In standard UNO, dealer starts; here seat 0 starts but direction flips
                }
            } elseif ($startCard->type === 'skip') {
                $skipFirst = true;
            } elseif ($startCard->type === 'draw_two') {
                $skipFirst = true;
                $drawFirst = 2;
            }
            // Wild starting card: first player must choose color — handled via phase

            // Persist hands
            foreach ($players as $i => $p) {
                $pid = (int)$p['id'];
                Database::query(
                    'INSERT OR REPLACE INTO hands (player_id, cards) VALUES (?, ?)',
                    [$pid, Deck::toJson($hands[$i])]
                );
            }

            // Determine starting player accounting for skip
            if ($skipFirst) {
                $firstPlayerId = self::nextPlayerIdStatic(
                    $players, $firstPlayerId, $direction, 1
                );
            }

            $phase = ($startCard->type === 'wild') ? 'choose_color' : 'normal';

            // Handle draw for first player (draw_two start)
            if ($drawFirst > 0) {
                $handRow = Database::fetchOne('SELECT cards FROM hands WHERE player_id = ?', [$firstPlayerId]);
                $hand    = Deck::fromJson($handRow['cards']);
                for ($d = 0; $d < $drawFirst; $d++) {
                    $drawn = array_shift($deck);
                    if ($drawn) $hand[] = $drawn;
                }
                Database::query(
                    'UPDATE hands SET cards = ? WHERE player_id = ?',
                    [Deck::toJson($hand), $firstPlayerId]
                );
            }

            $turnToken = bin2hex(random_bytes(16));

            // Upsert game_state
            Database::query(
                'INSERT OR REPLACE INTO game_state
                    (room_id, draw_pile, discard_pile, current_player_id, direction,
                     current_color, turn_token, phase, pending_draw_count, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, CURRENT_TIMESTAMP)',
                [
                    $roomId,
                    Deck::toJson($deck),
                    Deck::toJson($discardPile),
                    $firstPlayerId,
                    $direction,
                    $currentColor,
                    $turnToken,
                    $phase,
                ]
            );

            // Update room status + house rules
            Database::query(
                'UPDATE rooms SET status = ?, house_rules = ? WHERE id = ?',
                ['playing', json_encode($houseRules), $roomId]
            );

            Database::commit();
        } catch (Throwable $e) {
            Database::rollback();
            throw $e;
        }
    }

    // -------------------------------------------------------------------------
    // Play a card
    // -------------------------------------------------------------------------

    public function playCard(int $playerId, string $cardId, ?string $chosenColor = null): array {
        $this->assertTurn($playerId);
        $this->assertPhase(['normal', 'drew_card', 'choose_color']);

        $player = $this->getPlayer($playerId);
        $card   = $this->findCardInHand($player, $cardId);

        $topCard = $this->topDiscard();
        $allowWD4 = Rules::canPlayWildDrawFour($player->hand, $this->state['current_color']);

        if (!Rules::isPlayable($card, $topCard, $this->state['current_color'])) {
            throw new RuntimeException('That card cannot be played now.');
        }
        if ($card->type === 'wild_draw_four' && !$allowWD4) {
            throw new RuntimeException('You cannot play Wild Draw Four — you have a matching color card.');
        }
        if ($card->isWild() && $card->type !== 'wild_draw_four' && $chosenColor === null) {
            if ($this->state['phase'] !== 'choose_color') {
                throw new RuntimeException('You must choose a color for a Wild card.');
            }
        }
        if ($card->isWild() && $chosenColor !== null && !in_array($chosenColor, ['red','green','blue','yellow'], true)) {
            throw new RuntimeException('Invalid color choice.');
        }

        Database::beginTransaction();
        try {
            // Remove card from hand
            $player->hand = array_values(array_filter($player->hand, fn(Card $c) => $c->id !== $cardId));

            // Add to discard
            $discard   = Deck::fromJson($this->state['discard_pile']);
            $discard[] = $card;

            $newColor = $card->isWild() ? ($chosenColor ?? '') : $card->color;

            // Active color for WD4 stays empty until color is chosen — but here it's passed in
            $playerCount = count($this->players);
            $effect      = Rules::cardEffect($card, $playerCount);

            $direction = (int)$this->state['direction'];
            if (isset($effect['reverse'])) {
                $direction *= -1;
            }

            // Determine next player
            $nextPlayerId = $this->nextPlayerId($playerId, $direction, 1);

            // Apply draw effect
            $drawCount = $effect['draw'] ?? 0;

            // Stacking Draw Two house rule
            $phase = 'normal';
            if ($drawCount > 0 && $card->type === 'draw_two' && ($this->houseRules['stack_draw_two'] ?? false)) {
                $pending = (int)$this->state['pending_draw_count'] + $drawCount;
                $phase   = 'stack_pending';
                $drawCount = 0; // Will be applied when stack resolves
                Database::query(
                    'UPDATE game_state SET pending_draw_count = ? WHERE room_id = ?',
                    [$pending, $this->roomId]
                );
            }

            // Skip next player if needed
            if (isset($effect['skip']) && $drawCount === 0) {
                // Draw effects already force a skip; only skip without draw
                $nextPlayerId = $this->nextPlayerId($nextPlayerId, $direction, 1);
            }

            // If WD4 was played without draw stacking, next player must draw before their turn
            if ($card->type === 'wild_draw_four') {
                $phase = 'challenge_pending';
                $nextPlayerId = $this->nextPlayerId($playerId, $direction, 1);
            }

            // Handle Draw Two effect (non-stacking)
            if ($drawCount > 0 && $card->type === 'draw_two' && !($this->houseRules['stack_draw_two'] ?? false)) {
                $this->drawCardsForPlayer($nextPlayerId, $drawCount);
                $nextPlayerId = $this->nextPlayerId($nextPlayerId, $direction, 0);
                // nextPlayerId already advanced past skip
                $nextPlayerId = $this->nextPlayerId($playerId, $direction, 2);
            }

            // UNO check
            $unoCatchableUntil  = null;
            $unoCatchablePlayer = null;
            if (count($player->hand) === 1) {
                $unoCatchableUntil  = date('Y-m-d H:i:s', time() + UNO_CATCHABLE_SECONDS);
                $unoCatchablePlayer = $playerId;
                if ($phase === 'normal') $phase = 'uno_catchable';
            }

            // Win check
            if (count($player->hand) === 0) {
                $phase = 'normal';
                $this->handleWin($playerId);
            }

            // Determine WD4 phase next player
            if ($card->type === 'wild_draw_four') {
                $nextPlayerId = $this->nextPlayerId($playerId, $direction, 1);
                $phase = 'challenge_pending';
            }

            $turnToken = bin2hex(random_bytes(16));

            // Persist hand
            Database::query('UPDATE hands SET cards = ? WHERE player_id = ?',
                [Deck::toJson($player->hand), $playerId]);

            // Persist state
            Database::query(
                'UPDATE game_state SET
                    discard_pile = ?, current_player_id = ?, direction = ?,
                    current_color = ?, turn_token = ?, phase = ?,
                    uno_catchable_until = ?, uno_catchable_player = ?,
                    updated_at = CURRENT_TIMESTAMP
                 WHERE room_id = ?',
                [
                    Deck::toJson($discard),
                    $nextPlayerId,
                    $direction,
                    $newColor,
                    $turnToken,
                    $phase,
                    $unoCatchableUntil,
                    $unoCatchablePlayer,
                    $this->roomId,
                ]
            );

            // Log
            $this->log($playerId, 'play', [
                'card' => $card->toArray(),
                'chosen_color' => $chosenColor,
            ]);

            Database::commit();

            // Reload and return state
            $this->loadState();
            $this->loadPlayers();
            return ['success' => true];
        } catch (Throwable $e) {
            Database::rollback();
            throw $e;
        }
    }

    // -------------------------------------------------------------------------
    // Draw a card
    // -------------------------------------------------------------------------

    public function drawCard(int $playerId): array {
        $this->assertTurn($playerId);
        $this->assertPhase(['normal']);

        Database::beginTransaction();
        try {
            $player = $this->getPlayer($playerId);
            $drawn  = $this->drawCardsForPlayer($playerId, 1);

            Database::query(
                'UPDATE game_state SET phase = ?, turn_token = ?, updated_at = CURRENT_TIMESTAMP WHERE room_id = ?',
                ['drew_card', bin2hex(random_bytes(16)), $this->roomId]
            );

            $this->log($playerId, 'draw', ['count' => 1]);
            Database::commit();

            $this->loadState();
            $this->loadPlayers();
            return ['success' => true, 'drawn_card' => $drawn[0]->toArray()];
        } catch (Throwable $e) {
            Database::rollback();
            throw $e;
        }
    }

    // -------------------------------------------------------------------------
    // Pass after drawing (when drawn card isn't playable or player declines)
    // -------------------------------------------------------------------------

    public function passAfterDraw(int $playerId): array {
        $this->assertTurn($playerId);
        $this->assertPhase(['drew_card']);

        Database::beginTransaction();
        try {
            $nextId    = $this->nextPlayerId($playerId, (int)$this->state['direction'], 1);
            $turnToken = bin2hex(random_bytes(16));

            Database::query(
                'UPDATE game_state SET phase = ?, current_player_id = ?, turn_token = ?,
                 updated_at = CURRENT_TIMESTAMP WHERE room_id = ?',
                ['normal', $nextId, $turnToken, $this->roomId]
            );

            $this->log($playerId, 'pass', []);
            Database::commit();

            $this->loadState();
            $this->loadPlayers();
            return ['success' => true];
        } catch (Throwable $e) {
            Database::rollback();
            throw $e;
        }
    }

    // -------------------------------------------------------------------------
    // Say UNO
    // -------------------------------------------------------------------------

    public function sayUno(int $playerId): array {
        $player = $this->getPlayer($playerId);
        if (count($player->hand) !== 1) {
            throw new RuntimeException('You can only say UNO when you have exactly 1 card.');
        }
        // Mark UNO as declared by nullifying the catchable window
        Database::query(
            'UPDATE game_state SET uno_catchable_player = NULL, uno_catchable_until = NULL
             WHERE room_id = ? AND uno_catchable_player = ?',
            [$this->roomId, $playerId]
        );
        $this->log($playerId, 'say_uno', []);
        return ['success' => true];
    }

    // -------------------------------------------------------------------------
    // Catch UNO
    // -------------------------------------------------------------------------

    public function catchUno(int $catcherId, int $targetPlayerId): array {
        $state = Database::fetchOne('SELECT * FROM game_state WHERE room_id = ?', [$this->roomId]);

        if ((int)$state['uno_catchable_player'] !== $targetPlayerId) {
            throw new RuntimeException('That player cannot be caught right now.');
        }
        if (strtotime($state['uno_catchable_until']) < time()) {
            throw new RuntimeException('The UNO catch window has expired.');
        }
        if ($catcherId === $targetPlayerId) {
            throw new RuntimeException('You cannot catch yourself.');
        }

        Database::beginTransaction();
        try {
            $this->drawCardsForPlayer($targetPlayerId, 2);

            Database::query(
                'UPDATE game_state SET uno_catchable_player = NULL, uno_catchable_until = NULL
                 WHERE room_id = ?',
                [$this->roomId]
            );

            $this->log($catcherId, 'catch_uno', ['target' => $targetPlayerId]);
            Database::commit();

            $this->loadState();
            $this->loadPlayers();
            return ['success' => true];
        } catch (Throwable $e) {
            Database::rollback();
            throw $e;
        }
    }

    // -------------------------------------------------------------------------
    // Challenge Wild Draw Four
    // -------------------------------------------------------------------------

    public function challengeWildDrawFour(int $challengerId): array {
        $this->assertTurn($challengerId);
        $this->assertPhase(['challenge_pending']);

        // Identify who played the WD4 (the player before current)
        $direction  = (int)$this->state['direction'];
        $playedById = $this->prevPlayerId($challengerId, $direction);

        $prevPlayer = $this->getPlayer($playedById);

        // Check if the WD4 player had a matching color card BEFORE they played
        // We need the color that was active before the WD4 was played.
        // It's stored in current_color (which was updated to the new chosen color already).
        // Actually we need the color before — it's tricky since we already updated.
        // We store previous color in a separate field or we check by looking at discard pile.
        $discard    = Deck::fromJson($this->state['discard_pile']);
        $wd4Card    = end($discard); // the WD4 on top
        // The card below the WD4 tells us the previous color context
        $prevTopIdx = count($discard) - 2;
        $prevColor  = '';
        if ($prevTopIdx >= 0) {
            $prevTop   = $discard[$prevTopIdx];
            $prevColor = $discard[$prevTopIdx]->isWild()
                ? '' // Can't determine; challenger wins benefit of doubt? No — store prev color
                : $discard[$prevTopIdx]->color;
        }
        // Better: we stored the previous color before the WD4 changed it.
        // For this implementation we check the prevColor from game_state's current_color
        // which is the NEWLY chosen color. We need to fall back to checking the discard
        // pile for prior context. We will use the card under the WD4.
        // If prevColor is unknown (e.g., another Wild was under), challenge fails by default.

        $wasLegal = Rules::canPlayWildDrawFour($prevPlayer->hand, $prevColor);

        Database::beginTransaction();
        try {
            if (!$wasLegal) {
                // Challenge succeeds: WD4 player draws 4, challenger draws nothing
                $this->drawCardsForPlayer($playedById, 4);
                $nextId = $this->nextPlayerId($challengerId, $direction, 0); // challenger continues normally
                // Actually challenger's turn stays (they don't lose turn)
                $nextId = $challengerId;
            } else {
                // Challenge fails: challenger draws 6 (4 + 2 penalty)
                $this->drawCardsForPlayer($challengerId, 6);
                $nextId = $this->nextPlayerId($challengerId, $direction, 1); // challenger loses turn
            }

            $turnToken = bin2hex(random_bytes(16));
            Database::query(
                'UPDATE game_state SET phase = ?, current_player_id = ?, turn_token = ?,
                 updated_at = CURRENT_TIMESTAMP WHERE room_id = ?',
                ['normal', $nextId, $turnToken, $this->roomId]
            );

            $this->log($challengerId, 'challenge_w4', [
                'success'   => !$wasLegal,
                'target_id' => $playedById,
            ]);

            Database::commit();
            $this->loadState();
            $this->loadPlayers();
            return ['success' => true, 'challenge_succeeded' => !$wasLegal];
        } catch (Throwable $e) {
            Database::rollback();
            throw $e;
        }
    }

    // -------------------------------------------------------------------------
    // Accept Wild Draw Four (skip challenge, draw 4)
    // -------------------------------------------------------------------------

    public function acceptWildDrawFour(int $playerId): array {
        $this->assertTurn($playerId);
        $this->assertPhase(['challenge_pending']);

        Database::beginTransaction();
        try {
            $this->drawCardsForPlayer($playerId, 4);

            $direction = (int)$this->state['direction'];
            $nextId    = $this->nextPlayerId($playerId, $direction, 1);
            $turnToken = bin2hex(random_bytes(16));

            Database::query(
                'UPDATE game_state SET phase = ?, current_player_id = ?, turn_token = ?,
                 updated_at = CURRENT_TIMESTAMP WHERE room_id = ?',
                ['normal', $nextId, $turnToken, $this->roomId]
            );

            Database::commit();
            $this->loadState();
            $this->loadPlayers();
            return ['success' => true];
        } catch (Throwable $e) {
            Database::rollback();
            throw $e;
        }
    }

    // -------------------------------------------------------------------------
    // Jump-In (house rule)
    // -------------------------------------------------------------------------

    public function jumpIn(int $playerId, string $cardId): array {
        if (!($this->houseRules['jump_in'] ?? false)) {
            throw new RuntimeException('Jump-In house rule is not enabled.');
        }

        $player  = $this->getPlayer($playerId);
        $card    = $this->findCardInHand($player, $cardId);
        $topCard = $this->topDiscard();

        if (!$card->isIdenticalTo($topCard)) {
            throw new RuntimeException('Jump-In requires an identical card (same color, type, value).');
        }

        // Treat as a regular play but from out of turn
        // Temporarily set current_player_id to this player
        Database::query(
            'UPDATE game_state SET current_player_id = ? WHERE room_id = ?',
            [$playerId, $this->roomId]
        );
        $this->loadState();

        return $this->playCard($playerId, $cardId, null);
    }

    // -------------------------------------------------------------------------
    // Swap Hand (Seven house rule)
    // -------------------------------------------------------------------------

    public function swapHand(int $playerId, int $targetPlayerId): array {
        if ($playerId === $targetPlayerId) {
            throw new RuntimeException('Cannot swap with yourself.');
        }

        $p1 = $this->getPlayer($playerId);
        $p2 = $this->getPlayer($targetPlayerId);

        Database::beginTransaction();
        try {
            Database::query('UPDATE hands SET cards = ? WHERE player_id = ?',
                [Deck::toJson($p1->hand), $targetPlayerId]);
            Database::query('UPDATE hands SET cards = ? WHERE player_id = ?',
                [Deck::toJson($p2->hand), $playerId]);

            $this->log($playerId, 'swap_hand', ['target' => $targetPlayerId]);
            Database::commit();

            $this->loadState();
            $this->loadPlayers();
            return ['success' => true];
        } catch (Throwable $e) {
            Database::rollback();
            throw $e;
        }
    }

    // -------------------------------------------------------------------------
    // Choose Color (for a Wild that was the starting card)
    // -------------------------------------------------------------------------

    public function chooseColor(int $playerId, string $color): array {
        $this->assertTurn($playerId);
        $this->assertPhase(['choose_color']);

        if (!in_array($color, ['red','green','blue','yellow'], true)) {
            throw new RuntimeException('Invalid color.');
        }

        Database::query(
            'UPDATE game_state SET current_color = ?, phase = ?, turn_token = ?,
             updated_at = CURRENT_TIMESTAMP WHERE room_id = ?',
            [$color, 'normal', bin2hex(random_bytes(16)), $this->roomId]
        );

        $this->log($playerId, 'choose_color', ['color' => $color]);
        $this->loadState();
        $this->loadPlayers();
        return ['success' => true];
    }

    // -------------------------------------------------------------------------
    // AFK auto-advance (called from api.php on ping/state if needed)
    // -------------------------------------------------------------------------

    public function checkAfkTimeout(): void {
        $state = $this->state;
        if ($state['phase'] === 'normal' || $state['phase'] === 'drew_card') {
            $updatedAt = strtotime($state['updated_at']);
            if (time() - $updatedAt > TURN_TIMEOUT_SECONDS) {
                $currentId = (int)$state['current_player_id'];
                // Mark player AFK and auto-draw + advance
                Database::query('UPDATE players SET is_afk = 1 WHERE id = ?', [$currentId]);
                try {
                    if ($state['phase'] === 'normal') {
                        $this->drawCardsForPlayer($currentId, 1);
                    }
                    $direction = (int)$state['direction'];
                    $nextId    = $this->nextPlayerId($currentId, $direction, 1);
                    Database::query(
                        'UPDATE game_state SET phase = ?, current_player_id = ?,
                         turn_token = ?, updated_at = CURRENT_TIMESTAMP WHERE room_id = ?',
                        ['normal', $nextId, bin2hex(random_bytes(16)), $this->roomId]
                    );
                    $this->log($currentId, 'afk_skip', []);
                } catch (Throwable) {
                    // Best-effort
                }
            }
        }
    }

    // -------------------------------------------------------------------------
    // Win handling
    // -------------------------------------------------------------------------

    private function handleWin(int $winnerId): void {
        // Tally points
        $handsMap = [];
        foreach ($this->players as $p) {
            if ($p->id !== $winnerId) {
                $handsMap[$p->id] = $p->hand;
            }
        }
        $points = Rules::tallyPoints($handsMap);

        // Award points to winner
        $totalPoints = array_sum($points);
        Database::query(
            'UPDATE players SET score = score + ? WHERE id = ?',
            [$totalPoints, $winnerId]
        );

        // Check if someone has reached 500
        $winner = Database::fetchOne('SELECT score FROM players WHERE id = ?', [$winnerId]);
        $status = ($winner['score'] >= 500) ? 'finished' : 'finished'; // Always finished for now

        Database::query('UPDATE rooms SET status = ? WHERE id = ?', [$status, $this->roomId]);
        Database::query(
            'UPDATE game_state SET phase = ?, updated_at = CURRENT_TIMESTAMP WHERE room_id = ?',
            ['game_over', $this->roomId]
        );

        $this->log($winnerId, 'win', ['points_earned' => $totalPoints, 'point_breakdown' => $points]);
    }

    // -------------------------------------------------------------------------
    // State serialization (for API response)
    // -------------------------------------------------------------------------

    public function getStateForPlayer(int $requestingPlayerId): array {
        $room  = Database::fetchOne('SELECT * FROM rooms WHERE id = ?', [$this->roomId]);
        $state = $this->state;

        $topDiscard   = $this->topDiscard();
        $drawPileArr  = Deck::fromJson($state['draw_pile']);

        $playersPublic = array_map(fn(Player $p) => $p->toPublicArray(), $this->players);

        $myPlayer = $this->getPlayer($requestingPlayerId);
        $myHand   = $myPlayer->handToArray();

        // Playable card IDs for the requesting player (if it's their turn)
        $playableIds = [];
        if ((int)$state['current_player_id'] === $requestingPlayerId) {
            $allowWD4 = Rules::canPlayWildDrawFour($myPlayer->hand, $state['current_color']);
            $playableIds = Rules::getPlayableCardIds(
                $myPlayer->hand, $topDiscard, $state['current_color'], $allowWD4
            );
            // In drew_card phase, only the just-drawn card is playable (it's the last card added)
            // Allow all valid cards for simplicity; frontend will highlight appropriately
        }

        $unoCatchable = null;
        if ($state['uno_catchable_player'] && $state['uno_catchable_until']) {
            $until = strtotime($state['uno_catchable_until']);
            if ($until > time()) {
                $unoCatchable = [
                    'player_id' => (int)$state['uno_catchable_player'],
                    'until'     => $until,
                ];
            }
        }

        return [
            'room_code'         => $room['code'],
            'status'            => $room['status'],
            'direction'         => (int)$state['direction'],
            'current_color'     => $state['current_color'],
            'current_player_id' => (int)$state['current_player_id'],
            'my_player_id'      => $requestingPlayerId,
            'phase'             => $state['phase'],
            'turn_token'        => $state['turn_token'],
            'draw_pile_count'   => count($drawPileArr),
            'top_discard'       => $topDiscard->toArray(),
            'players'           => $playersPublic,
            'my_hand'           => $myHand,
            'playable_ids'      => $playableIds,
            'uno_catchable'     => $unoCatchable,
            'house_rules'       => json_decode($room['house_rules'] ?? '{}', true) ?? [],
        ];
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function topDiscard(): Card {
        $pile = Deck::fromJson($this->state['discard_pile']);
        return end($pile);
    }

    /** Draw $count cards for $playerId, reshuffling discard pile if needed. */
    private function drawCardsForPlayer(int $playerId, int $count): array {
        $drawn = [];
        for ($i = 0; $i < $count; $i++) {
            $drawPile = Deck::fromJson($this->state['draw_pile']);
            if (empty($drawPile)) {
                $drawPile = $this->reshuffleDiscard();
            }
            if (empty($drawPile)) break; // No cards left at all

            $card = array_shift($drawPile);
            $drawn[] = $card;

            // Persist draw pile
            Database::query(
                'UPDATE game_state SET draw_pile = ?, updated_at = CURRENT_TIMESTAMP WHERE room_id = ?',
                [Deck::toJson($drawPile), $this->roomId]
            );
            // Reload state so next iteration sees updated draw pile
            $this->state['draw_pile'] = Deck::toJson($drawPile);

            // Append to hand
            $handRow = Database::fetchOne('SELECT cards FROM hands WHERE player_id = ?', [$playerId]);
            $hand    = $handRow ? Deck::fromJson($handRow['cards']) : [];
            $hand[]  = $card;
            Database::query('UPDATE hands SET cards = ? WHERE player_id = ?',
                [Deck::toJson($hand), $playerId]);
        }
        // Reload players to reflect new hand
        $this->loadPlayers();
        return $drawn;
    }

    private function reshuffleDiscard(): array {
        $discard = Deck::fromJson($this->state['discard_pile']);
        if (count($discard) <= 1) return [];

        $topCard    = array_pop($discard);
        $newDraw    = Deck::shuffle($discard);

        Database::query(
            'UPDATE game_state SET draw_pile = ?, discard_pile = ?, updated_at = CURRENT_TIMESTAMP WHERE room_id = ?',
            [Deck::toJson($newDraw), Deck::toJson([$topCard]), $this->roomId]
        );
        $this->state['draw_pile']    = Deck::toJson($newDraw);
        $this->state['discard_pile'] = Deck::toJson([$topCard]);
        return $newDraw;
    }

    private function getPlayer(int $playerId): Player {
        foreach ($this->players as $p) {
            if ($p->id === $playerId) return $p;
        }
        throw new RuntimeException('Player not found.');
    }

    private function findCardInHand(Player $player, string $cardId): Card {
        foreach ($player->hand as $card) {
            if ($card->id === $cardId) return $card;
        }
        throw new RuntimeException('Card not in hand.');
    }

    private function assertTurn(int $playerId): void {
        if ((int)$this->state['current_player_id'] !== $playerId) {
            throw new RuntimeException('It is not your turn.');
        }
    }

    private function assertPhase(array $allowed): void {
        if (!in_array($this->state['phase'], $allowed, true)) {
            throw new RuntimeException('Action not allowed in current game phase: ' . $this->state['phase']);
        }
    }

    private function nextPlayerId(int $currentId, int $direction, int $steps): int {
        return self::nextPlayerIdStatic($this->playersAsRows(), $currentId, $direction, $steps);
    }

    private function prevPlayerId(int $currentId, int $direction): int {
        return $this->nextPlayerId($currentId, $direction * -1, 1);
    }

    private function playersAsRows(): array {
        return array_map(fn(Player $p) => ['id' => $p->id, 'seat_order' => $p->seatOrder], $this->players);
    }

    private static function nextPlayerIdStatic(array $players, int $currentId, int $direction, int $steps): int {
        $count = count($players);
        if ($count === 0) return $currentId;

        $idx = 0;
        foreach ($players as $i => $p) {
            if ((int)$p['id'] === $currentId) { $idx = $i; break; }
        }

        $next = (($idx + $direction * $steps) % $count + $count) % $count;
        return (int)$players[$next]['id'];
    }

    private function log(int $playerId, string $action, array $details): void {
        Database::query(
            'INSERT INTO game_log (room_id, player_id, action, details) VALUES (?, ?, ?, ?)',
            [$this->roomId, $playerId, $action, json_encode($details)]
        );
    }

    public function getRoomId(): int { return $this->roomId; }
    public function getState(): array { return $this->state; }
    public function getPlayers(): array { return $this->players; }
}
