/* UNO Online – Game client */
/* global BASE_URL, MY_ID, ROOM_CODE, IS_HOST */

let lastTurnToken     = null;
let pendingWildCardId = null;
let toastTimer        = null;
let gameState         = null;

// ─── Polling ────────────────────────────────────────────────────────────────
async function pollState() {
    try {
        const res = await fetch(`${BASE_URL}/api.php?action=state`);
        if (res.status === 429) return;
        const data = await res.json();
        if (!data.success || !data.state) return;

        gameState = data.state;

        if (gameState.phase === 'game_over' || gameState.status === 'finished') {
            renderWinScreen(gameState);
            return;
        }

        if (gameState.turn_token !== lastTurnToken) {
            lastTurnToken = gameState.turn_token;
            render(gameState);
        } else {
            updateCatchCountdown(gameState);
        }
    } catch (_) { /* ignore transient errors */ }
}

setInterval(pollState, 1500);
setInterval(ping, 10000);
pollState();

async function ping() {
    await fetch(`${BASE_URL}/api.php`, {
        method:  'POST',
        headers: { 'Content-Type': 'application/json' },
        body:    JSON.stringify({ action: 'ping' })
    });
}

// ─── Main render ─────────────────────────────────────────────────────────────
function render(st) {
    renderTopDiscard(st.top_discard, st.current_color);
    renderDrawPile(st.draw_pile_count);
    renderPlayerBar(st.players, st.current_player_id, st.direction);
    renderMyHand(st.my_hand, st.playable_ids, st.current_player_id === MY_ID, st.phase, st);
    renderActionButtons(st);
    updateDirectionIndicator(st.direction);
    updateCatchCountdown(st);
}

// ─── Top discard card ────────────────────────────────────────────────────────
function renderTopDiscard(card, activeColor) {
    const el = document.getElementById('top-discard-card');
    el.className = 'card';
    el.innerHTML = buildCardInner(card);
    applyCardColor(el, card.color === 'wild' ? activeColor : card.color);

    const ring = document.getElementById('color-ring');
    ring.className = 'color-ring color-ring-' + (activeColor || 'wild');
}

// ─── Draw pile ───────────────────────────────────────────────────────────────
function renderDrawPile(count) {
    document.getElementById('draw-count').textContent = count;
    const el = document.getElementById('draw-pile-wrap');
    const clickable = gameState &&
        gameState.current_player_id === MY_ID &&
        gameState.phase === 'normal';
    el.style.cursor = clickable ? 'pointer' : 'default';
    el.style.opacity = clickable ? '1' : '0.7';
}

// ─── Player bar ──────────────────────────────────────────────────────────────
function renderPlayerBar(players, currentPlayerId, direction) {
    const bar = document.getElementById('player-bar');
    bar.innerHTML = '';
    players.forEach(p => {
        if (p.id === MY_ID) return;
        const div = document.createElement('div');
        div.className = 'player-chip' + (p.id === currentPlayerId ? ' active-turn' : '');

        // UNO warning if 1 card
        const unoAlert = p.card_count === 1 ? ' <span class="uno-alert">UNO!</span>' : '';

        div.innerHTML = `
            <div class="chip-name">
                ${escHtml(p.name)}
                ${p.is_host ? ' 👑' : ''}
                ${p.is_afk  ? ' 💤' : ''}
                ${unoAlert}
            </div>
            <div class="chip-cards">${p.card_count} card${p.card_count !== 1 ? 's' : ''}</div>
        `;
        bar.appendChild(div);
    });
}

// ─── My hand ─────────────────────────────────────────────────────────────────
function renderMyHand(hand, playableIds, isMyTurn, phase, st) {
    const container = document.getElementById('my-hand');
    container.innerHTML = '';

    // Remove stale label if present
    const old = document.getElementById('my-label');
    if (old) old.remove();

    const canPlay = isMyTurn && (phase === 'normal' || phase === 'drew_card');

    hand.forEach(card => {
        const playable = canPlay && playableIds.includes(card.id);
        const el = document.createElement('div');
        el.className = 'card hand-card' + (playable ? ' playable' : ' dimmed');
        el.dataset.id = card.id;
        el.innerHTML  = buildCardInner(card);
        applyCardColor(el, card.color);

        if (playable) {
            el.addEventListener('click', () => handleCardClick(card, st));
        }
        container.appendChild(el);
    });

    // Name/count label
    const myInfo = st.players.find(p => p.id === MY_ID);
    if (myInfo) {
        const label = document.createElement('div');
        label.className = 'my-label';
        label.id = 'my-label';
        label.innerHTML = `
            <span>${escHtml(myInfo.name)} <em style="opacity:.6">(You)</em></span>
            <span>${myInfo.card_count} card${myInfo.card_count !== 1 ? 's' : ''}</span>
        `;
        container.parentElement.appendChild(label);
    }
}

// ─── Card click handler ────────────────────────────────────────────────────
function handleCardClick(card, st) {
    if (card.color === 'wild') {
        pendingWildCardId = card.id;
        document.getElementById('color-modal').style.display = 'flex';
        return;
    }

    // Seven rule: after playing a 7, prompt hand swap
    if (st.house_rules?.seven_zero && card.type === 'number' && card.value === 7) {
        playCard(card.id, null).then(res => {
            if (res?.success && res.state) openSwapModal(res.state.players);
        });
        return;
    }

    playCard(card.id, null);
}

async function pickColor(color) {
    document.getElementById('color-modal').style.display = 'none';
    if (pendingWildCardId) {
        await playCard(pendingWildCardId, color);
        pendingWildCardId = null;
    }
}

// ─── Action buttons ──────────────────────────────────────────────────────────
function renderActionButtons(st) {
    const isMyTurn = st.current_player_id === MY_ID;
    const phase    = st.phase;

    show('btn-pass',      isMyTurn && phase === 'drew_card');
    show('btn-uno',       isMyTurn && st.my_hand.length === 1);
    show('btn-challenge', isMyTurn && phase === 'challenge_pending');
    show('btn-accept-w4', isMyTurn && phase === 'challenge_pending');

    const catchable = st.uno_catchable;
    const canCatch  = !!catchable && catchable.player_id !== MY_ID;
    show('btn-catch-uno', canCatch);
}

function show(id, visible) {
    const el = document.getElementById(id);
    if (el) el.style.display = visible ? 'inline-flex' : 'none';
}

// ─── UNO catch countdown ─────────────────────────────────────────────────────
function updateCatchCountdown(st) {
    if (st.uno_catchable && st.uno_catchable.player_id !== MY_ID) {
        const secs = Math.max(0, st.uno_catchable.until - Math.floor(Date.now() / 1000));
        const el   = document.getElementById('catch-countdown');
        if (el) el.textContent = secs;
    }
}

// ─── Direction indicator ─────────────────────────────────────────────────────
function updateDirectionIndicator(direction) {
    const el = document.getElementById('direction-indicator');
    if (!el) return;
    el.textContent = direction === 1 ? '↻' : '↺';
    el.title = direction === 1 ? 'Clockwise' : 'Counter-clockwise';
}

// ─── API helpers ─────────────────────────────────────────────────────────────
async function playCard(cardId, chosenColor) {
    const body = { action: 'play', card_id: cardId };
    if (chosenColor) body.chosen_color = chosenColor;

    const res = await api(body);
    if (!res.success) { toast('❌ ' + res.error); return res; }
    lastTurnToken = null;
    if (res.state) render(res.state);
    return res;
}

async function drawCard() {
    if (!gameState || gameState.current_player_id !== MY_ID) return;
    if (gameState.phase !== 'normal') return;

    const res = await api({ action: 'draw' });
    if (!res.success) { toast('❌ ' + res.error); return; }
    lastTurnToken = null;
    if (res.state) render(res.state);
    if (res.drawn_card) toast('Drew: ' + cardLabel(res.drawn_card));
}

async function passAfterDraw() {
    const res = await api({ action: 'pass' });
    if (!res.success) { toast('❌ ' + res.error); return; }
    lastTurnToken = null;
    if (res.state) render(res.state);
}

async function sayUno() {
    const res = await api({ action: 'say_uno' });
    if (!res.success) { toast('❌ ' + res.error); return; }
    toast('UNO! 🎉');
    if (res.state) render(res.state);
}

async function catchUno() {
    if (!gameState?.uno_catchable) return;
    const res = await api({ action: 'catch_uno', target_player_id: gameState.uno_catchable.player_id });
    if (!res.success) { toast('❌ ' + res.error); return; }
    toast('Caught UNO! +2 cards penalty.');
    lastTurnToken = null;
    if (res.state) render(res.state);
}

async function challengeWD4() {
    const res = await api({ action: 'challenge_w4' });
    if (!res.success) { toast('❌ ' + res.error); return; }
    toast(res.challenge_succeeded
        ? '✅ Challenge succeeded! Opponent draws 4.'
        : '❌ Challenge failed! You draw 6.');
    lastTurnToken = null;
    if (res.state) render(res.state);
}

async function acceptWD4() {
    const res = await api({ action: 'accept_w4' });
    if (!res.success) { toast('❌ ' + res.error); return; }
    lastTurnToken = null;
    if (res.state) render(res.state);
}

async function swapHand(targetId) {
    closeSwapModal();
    const res = await api({ action: 'swap_hand', target_player_id: targetId });
    if (!res.success) { toast('❌ ' + res.error); return; }
    toast('Hands swapped!');
    lastTurnToken = null;
    if (res.state) render(res.state);
}

function openSwapModal(players) {
    const list = document.getElementById('swap-player-list');
    list.innerHTML = '';
    players.forEach(p => {
        if (p.id === MY_ID) return;
        const btn = document.createElement('button');
        btn.className = 'btn-action btn-secondary swap-choice';
        btn.textContent = `${p.name} (${p.card_count} cards)`;
        btn.onclick = () => swapHand(p.id);
        list.appendChild(btn);
    });
    document.getElementById('swap-modal').style.display = 'flex';
}

function closeSwapModal() {
    document.getElementById('swap-modal').style.display = 'none';
}

async function api(body) {
    try {
        const res = await fetch(`${BASE_URL}/api.php`, {
            method:  'POST',
            headers: { 'Content-Type': 'application/json' },
            body:    JSON.stringify(body)
        });
        return await res.json();
    } catch (_) {
        return { success: false, error: 'Network error.' };
    }
}

// ─── Win screen ────────────────────────────────────────────────────────────
function renderWinScreen(st) {
    const overlay = document.getElementById('win-overlay');
    if (overlay.style.display === 'flex') return;

    const winner = st.players.reduce((a, b) => b.score > a.score ? b : a, st.players[0]);
    document.getElementById('win-title').textContent = `🎉 ${escHtml(winner.name)} Wins!`;

    const scoresHtml = [...st.players]
        .sort((a, b) => b.score - a.score)
        .map(p => `<div class="score-row">
            <span>${escHtml(p.name)}</span>
            <span>${p.score} pts</span>
        </div>`).join('');
    document.getElementById('win-scores').innerHTML = scoresHtml;

    if (IS_HOST) {
        document.getElementById('play-again-area').innerHTML =
            `<button class="btn-action btn-primary"
                onclick="window.location.href='${BASE_URL}/lobby.php?room=${ROOM_CODE}'">
                Play Again
            </button>`;
    } else {
        document.getElementById('play-again-area').innerHTML =
            `<p style="color:#a8c7a0">Waiting for host to start a new round…</p>`;
    }

    overlay.style.display = 'flex';
}

// ─── Card rendering ──────────────────────────────────────────────────────────
function buildCardInner(card) {
    const label = cardLabel(card);
    return `
        <div class="card-corner card-corner-tl">${label}</div>
        <div class="card-center-oval">
            <span class="card-center-value">${label}</span>
        </div>
        <div class="card-corner card-corner-br">${label}</div>
    `;
}

function cardLabel(card) {
    const map = {
        number:         String(card.value),
        skip:           '⊘',
        reverse:        '⇄',
        draw_two:       '+2',
        wild:           'W',
        wild_draw_four: 'W+4',
    };
    return map[card.type] ?? '?';
}

function applyCardColor(el, color) {
    el.classList.remove('color-red','color-green','color-blue','color-yellow','color-wild');
    el.classList.add('color-' + (color || 'wild'));
}

// ─── Toast ───────────────────────────────────────────────────────────────────
function toast(msg) {
    const el = document.getElementById('toast');
    el.textContent = msg;
    el.classList.add('show');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => el.classList.remove('show'), 3000);
}

// ─── Utilities ───────────────────────────────────────────────────────────────
function escHtml(str) {
    return String(str)
        .replace(/&/g,  '&amp;')
        .replace(/</g,  '&lt;')
        .replace(/>/g,  '&gt;')
        .replace(/"/g,  '&quot;')
        .replace(/'/g,  '&#039;');
}
