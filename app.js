// Osm barev, které jdou od sebe rozeznat i při barvosleposti. Další závodníci jsou šedí
// a barvu dostanou, až se nějaká uvolní.
const COLORS = ['#257de0', '#f47230', '#00b894', '#f2a600', '#ee7fac', '#008a17', '#6a4ce2', '#ec4647'];
const GRAY = '#a3a39d';
const INK = '#141414';
const MUTED = '#5c5c5c';
const GRID = '#e7e7e4';
const CHART_FONT = '"Bricolage Grotesque", "Segoe UI", sans-serif';

const MAX_ATHLETES = 80; // víc jich server najednou nevrátí
const MONTHS = ['led', 'úno', 'bře', 'dub', 'kvě', 'čvn', 'čvc', 'srp', 'zář', 'říj', 'lis', 'pro'];
const MONTHS_LONG = ['leden', 'únor', 'březen', 'duben', 'květen', 'červen', 'červenec', 'srpen', 'září', 'říjen', 'listopad', 'prosinec'];

if (window.Chart) {
  Chart.defaults.font.family = CHART_FONT;
  Chart.defaults.color = MUTED;
}

const $ = (id) => document.getElementById(id);

const state = {
  types: [], // { id, name, from, to }, to je null, dokud ranking vychází
  typeId: null,
  period: 'lastYear', // 'lastYear' | 'threeYears' | 'all' | 'custom'
  gender: 'A', // co je v grafu, když jsou vybraní muži i ženy: 'A' | 'M' | 'F'
  athletes: loadSaved(), // { reg_no, name, slot }
  clubMembers: [],
  months: [],
  series: [],
  sort: { key: 'now', dir: 1 },
  hovered: null,
  pinned: null,
  chart: null,
  searchTimer: null,
  searchLoadId: 0,
  chartLoadId: 0,
  registrationsAsked: false,
};

/* ---------- Pomocné funkce ---------- */

function loadSaved() {
  try {
    const parsed = JSON.parse(localStorage.getItem('oris_selected_athletes') || '[]');
    return Array.isArray(parsed) ? parsed.filter((a) => a && a.reg_no) : [];
  } catch (_) {
    return [];
  }
}

function save() {
  try {
    localStorage.setItem('oris_selected_athletes', JSON.stringify(state.athletes));
  } catch (_) {
    // Úložiště nemusí být k dispozici (např. privátní režim).
  }
}

function escapeHtml(str) {
  return String(str ?? '')
    .replaceAll('&', '&amp;')
    .replaceAll('<', '&lt;')
    .replaceAll('>', '&gt;')
    .replaceAll('"', '&quot;')
    .replaceAll("'", '&#39;');
}

function showStatus(msg) {
  $('statusBar').textContent = msg || '';
  $('statusBar').classList.toggle('hidden', !msg);
}

async function api(params) {
  // Mezipaměť hostingu umí vracet i hodinu staré odpovědi, proto je každá adresa jiná.
  const res = await fetch(`api.php?${new URLSearchParams({ ...params, _: Date.now() })}`);
  return res.json();
}

const monthNow = () => {
  const now = new Date();
  return `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}`;
};
const yearsBefore = (m, n) => `${Number(m.slice(0, 4)) - n}${m.slice(4)}`;
const currentType = () => state.types.find((t) => String(t.id) === state.typeId);
const minMonth = () => currentType().from;
const maxMonth = () => currentType().to ?? monthNow();
const clampMonth = (m) => (m < minMonth() ? minMonth() : m > maxMonth() ? maxMonth() : m);
/** Nad dva roky se graf i tabulka přepnou z měsíců na sezony. */
const isLong = () => state.months.length > 24;
const newYear = (i) => i === 0 || state.months[i].slice(0, 4) !== state.months[i - 1].slice(0, 4);
const monthShort = (m) => MONTHS[Number(m.slice(5, 7)) - 1];
const monthLong = (m) => `${MONTHS_LONG[Number(m.slice(5, 7)) - 1]} ${m.slice(0, 4)}`;

/** Registračka je oddíl, ročník a pořadové číslo, které mají ženy od 50 výš. */
const genderOf = (regNo) => (Number(regNo.slice(-2)) >= 50 ? 'F' : 'M');

/** „Tobias Pekárek“ → „T. Pekárek“ */
function shortName(name) {
  const parts = name.split(' ');
  return parts.length > 1 ? `${parts[0][0]}. ${parts.slice(1).join(' ')}` : name;
}

const colorOf = (athlete) => COLORS[athlete.slot] ?? GRAY;

/** Barva patří závodníkovi: kdo ji má, tomu zůstane, i když někdo jiný ubude. */
function assignColors() {
  const used = new Set();
  state.athletes.forEach((a) => {
    if (COLORS[a.slot] && !used.has(a.slot)) used.add(a.slot);
    else a.slot = null;
  });
  state.athletes.forEach((a) => {
    if (a.slot !== null) return;
    const free = COLORS.findIndex((_, i) => !used.has(i));
    if (free === -1) return;
    a.slot = free;
    used.add(free);
  });
}

/* ---------- Výběr závodníků ---------- */

const isSelected = (regNo) => state.athletes.some((a) => a.reg_no === regNo);

function setAthletes(list) {
  state.athletes = list.slice(0, MAX_ATHLETES);
  if (!isSelected(state.pinned)) state.pinned = null;
  state.hovered = null;
  assignColors();
  save();
  updateClubPills();
  refresh();
  if (list.length > MAX_ATHLETES) {
    $('limitNote').textContent = `Najednou jde zobrazit nejvýš ${MAX_ATHLETES} závodníků, zbytek jsem vynechal.`;
  }
  $('limitNote').classList.toggle('hidden', list.length <= MAX_ATHLETES);
}

function addAthletes(list) {
  const fresh = list.filter((a) => a.reg_no && !isSelected(a.reg_no))
    .map((a) => ({ reg_no: a.reg_no, name: a.name || a.reg_no }));
  if (fresh.length) setAthletes([...state.athletes, ...fresh]);
}

function removeAthletes(regNos) {
  const gone = new Set(regNos);
  setAthletes(state.athletes.filter((a) => !gone.has(a.reg_no)));
}

/* Vyhledávání */

function closeSearch() {
  $('searchResults').classList.add('hidden');
}

function pickFromSearch(item) {
  addAthletes([{ reg_no: item.dataset.reg, name: item.dataset.name }]);
  state.pinned = item.dataset.reg; // nově přidaný je hned vidět
  $('athleteSearch').value = '';
  $('athleteSearch').focus();
  closeSearch();
  highlight();
}

$('athleteSearch').addEventListener('input', () => {
  clearTimeout(state.searchTimer);
  const thisSearch = ++state.searchLoadId;
  const q = $('athleteSearch').value.trim();
  if (q.length < 2) {
    closeSearch();
    return;
  }
  state.searchTimer = setTimeout(async () => {
    try {
      const { athletes = [] } = await api({ action: 'search', type_id: state.typeId, q });
      if (thisSearch !== state.searchLoadId) return;
      $('searchResults').innerHTML = athletes.length
        ? athletes.map((a) => `
          <button type="button" class="dropdown-item" data-reg="${escapeHtml(a.reg_no)}" data-name="${escapeHtml(a.name)}">
            <span><strong>${escapeHtml(a.name)}</strong> ${escapeHtml(a.reg_no)}</span>
            <span class="note">${isSelected(a.reg_no) ? 'už je v grafu' : `nejlépe ${escapeHtml(a.best_rank)}.`}</span>
          </button>`).join('')
        : '<p class="dropdown-empty">V tomhle rankingu nikdo takový není.</p>';
      $('searchResults').classList.remove('hidden');
    } catch (_) {
      closeSearch();
    }
  }, 250);
});

$('searchResults').addEventListener('click', (e) => {
  const item = e.target.closest('[data-reg]');
  if (item) pickFromSearch(item);
});

document.querySelector('.search-wrapper').addEventListener('keydown', (e) => {
  const items = [...$('searchResults').querySelectorAll('[data-reg]')];
  if (e.key === 'Escape') closeSearch();
  if ($('searchResults').classList.contains('hidden') || !items.length) return;
  const at = items.indexOf(document.activeElement);
  if (e.key === 'Enter' && at === -1) {
    e.preventDefault();
    pickFromSearch(items[0]);
  } else if (e.key === 'ArrowDown') {
    e.preventDefault();
    items[Math.min(at + 1, items.length - 1)].focus();
  } else if (e.key === 'ArrowUp') {
    e.preventDefault();
    if (at <= 0) $('athleteSearch').focus();
    else items[at - 1].focus();
  }
});

document.addEventListener('click', (e) => {
  if (!e.target.closest('.search-wrapper')) closeSearch();
});

/* Oddíl */

function updateClubPills() {
  $('clubMembersList').querySelectorAll('.member-pill').forEach((pill) => {
    const on = isSelected(pill.dataset.reg);
    pill.classList.toggle('selected', on);
    pill.setAttribute('aria-pressed', on);
  });
}

$('clubForm').addEventListener('submit', async (e) => {
  e.preventDefault();
  const club = $('clubCode').value.trim().toUpperCase();
  if (!club) return;
  showStatus(`Načítám oddíl ${club}…`);
  try {
    const { athletes = [] } = await api({ action: 'search', type_id: state.typeId, club });
    showStatus('');
    state.clubMembers = athletes;
    $('clubMembersTitle').textContent = `${club}: ${athletes.length} závodníků v rankingu`;
    $('clubMembersList').innerHTML = athletes.length
      ? athletes.map((a) => `<button type="button" class="member-pill" data-reg="${escapeHtml(a.reg_no)}">${escapeHtml(a.name)}</button>`).join('')
      : '<span>V tomhle rankingu z oddílu nikdo není. Zkontrolujte zkratku.</span>';
    updateClubPills();
    $('clubMembersBox').classList.remove('hidden');
  } catch (_) {
    showStatus('Oddíl se nepodařilo načíst, zkuste to znovu.');
  }
});

$('clubMembersList').addEventListener('click', (e) => {
  const pill = e.target.closest('.member-pill');
  if (!pill) return;
  if (isSelected(pill.dataset.reg)) removeAthletes([pill.dataset.reg]);
  else addAthletes(state.clubMembers.filter((a) => a.reg_no === pill.dataset.reg));
});

$('btnOnlyClub').addEventListener('click', () => {
  setAthletes(state.clubMembers.map((a) => state.athletes.find((s) => s.reg_no === a.reg_no) || { reg_no: a.reg_no, name: a.name }));
});
$('btnAddClub').addEventListener('click', () => addAthletes(state.clubMembers));
$('btnRemoveClub').addEventListener('click', () => removeAthletes(state.clubMembers.map((a) => a.reg_no)));
$('btnCloseClub').addEventListener('click', () => $('clubMembersBox').classList.add('hidden'));

/* TOP 10 */

async function loadTop10(gender) {
  try {
    const { athletes = [] } = await api({ action: 'top', type_id: state.typeId, gender, limit: 10 });
    return athletes.map((a) => ({ reg_no: a.reg_no, name: a.name }));
  } catch (_) {
    showStatus('TOP 10 se nepodařilo načíst, zkuste to znovu.');
    return [];
  }
}

document.querySelectorAll('[data-top]').forEach((btn) => btn.addEventListener('click', async () => {
  const list = await loadTop10(btn.dataset.top);
  if (!list.length) return;
  if ($('keepSelection').checked) addAthletes(list);
  else setAthletes(list);
}));

$('btnClearAll').addEventListener('click', () => setAthletes([]));

/* ---------- Ranking, období, odkaz ---------- */

function getRange() {
  const to = maxMonth();
  if (state.period === 'all') return { from: minMonth(), to };
  if (state.period === 'custom') return { from: $('dateFrom').value, to: $('dateTo').value };
  return { from: clampMonth(yearsBefore(to, state.period === 'threeYears' ? 3 : 1)), to };
}

function setPeriod(period) {
  state.period = period;
  document.querySelectorAll('[data-period]').forEach((b) => {
    b.classList.toggle('active', b.dataset.period === period);
    b.setAttribute('aria-pressed', b.dataset.period === period);
  });
  $('customDatesBox').classList.toggle('hidden', period !== 'custom');
}

document.querySelectorAll('[data-period]').forEach((b) => b.addEventListener('click', () => {
  setPeriod(b.dataset.period);
  refresh();
}));

$('dateFrom').addEventListener('change', () => {
  $('dateFrom').value = clampMonth($('dateFrom').value || minMonth());
  if ($('dateFrom').value > $('dateTo').value) $('dateTo').value = $('dateFrom').value;
  refresh();
});
$('dateTo').addEventListener('change', () => {
  $('dateTo').value = clampMonth($('dateTo').value || maxMonth());
  if ($('dateTo').value < $('dateFrom').value) $('dateFrom').value = $('dateTo').value;
  refresh();
});

/** Přizpůsobí výběr období tomu, z jakých let ranking je. */
function applyType() {
  $('dateFrom').min = $('dateTo').min = minMonth();
  $('dateFrom').max = $('dateTo').max = maxMonth();
  $('dateFrom').value = clampMonth($('dateFrom').value || yearsBefore(maxMonth(), 1));
  $('dateTo').value = clampMonth($('dateTo').value || maxMonth());
  if ($('dateFrom').value >= $('dateTo').value) $('dateFrom').value = minMonth();
  // Tři roky mají smysl, jen když jich ranking tolik má.
  const long = yearsBefore(maxMonth(), 3) > minMonth();
  document.querySelector('[data-period="threeYears"]').classList.toggle('hidden', !long);
  if (!long && state.period === 'threeYears') setPeriod('all');
}

$('rankingType').addEventListener('change', () => {
  state.typeId = $('rankingType').value;
  $('clubMembersBox').classList.add('hidden'); // členové se liší podle rankingu
  applyType();
  if (currentType().to) setPeriod('all'); // u ukončeného rankingu jde hlavně o historii
  refresh();
});

document.querySelectorAll('[data-gender]').forEach((b) => b.addEventListener('click', () => {
  state.gender = b.dataset.gender;
  draw();
}));

function shareUrl() {
  const params = new URLSearchParams();
  if (state.typeId) params.set('type', state.typeId);
  params.set('period', state.period);
  if (state.period === 'custom') {
    params.set('from', $('dateFrom').value);
    params.set('to', $('dateTo').value);
  }
  if (state.athletes.length) params.set('regs', state.athletes.map((a) => a.reg_no).join(','));
  const url = new URL(window.location.href);
  url.search = params.toString().replaceAll('%2C', ',');
  return url.toString();
}

function readUrl() {
  const params = new URLSearchParams(window.location.search);
  const isMonth = (v) => /^\d{4}-\d{2}/.test(v || '');

  if (isMonth(params.get('from'))) $('dateFrom').value = params.get('from').slice(0, 7);
  if (isMonth(params.get('to'))) $('dateTo').value = params.get('to').slice(0, 7);

  const period = params.get('period');
  if (['lastYear', 'threeYears', 'all', 'custom'].includes(period)) setPeriod(period);
  else setPeriod(params.has('from') || params.has('to') ? 'custom' : 'lastYear');

  if (params.has('regs')) {
    const regs = [...new Set(params.get('regs').split(',').map((r) => r.trim().toUpperCase()).filter(Boolean))];
    state.athletes = regs.slice(0, MAX_ATHLETES).map((reg) => state.athletes.find((a) => a.reg_no === reg) || { reg_no: reg, name: reg });
  }
  assignColors();
}

$('btnShareLink').addEventListener('click', async () => {
  try {
    await navigator.clipboard.writeText(shareUrl());
    $('shareFeedback').textContent = 'Odkaz zkopírován';
  } catch (_) {
    window.prompt('Zkopírujte odkaz pro sdílení:', shareUrl());
  }
  setTimeout(() => { $('shareFeedback').textContent = ''; }, 3000);
});

async function loadTypes() {
  const wanted = new URLSearchParams(window.location.search).get('type');
  const { types = [] } = await api({ action: 'types' });
  state.types = types;
  $('rankingType').innerHTML = types.map((t) => `<option value="${escapeHtml(t.id)}">${escapeHtml(t.name)}</option>`).join('');
  state.typeId = String((types.find((t) => String(t.id) === wanted) || types[0]).id);
  $('rankingType').value = state.typeId;
  applyType();
}

/* ---------- Načtení a vykreslení ---------- */

/** Po změně oddílu má závodník novou registračku. Server vrací tu poslední a k ní i ty, na které jsme se ptali. */
function useCurrentRegs(series) {
  const byAlias = new Map(series.flatMap((s) => s.aliases.map((alias) => [alias, s])));
  const seen = new Set();
  state.athletes = state.athletes.filter((a) => {
    const s = byAlias.get(a.reg_no);
    if (s) {
      if (state.pinned === a.reg_no) state.pinned = s.reg_no;
      a.reg_no = s.reg_no;
      if (s.name !== s.reg_no) a.name = s.name;
    }
    return !seen.has(a.reg_no) && seen.add(a.reg_no);
  });
  assignColors();
  save();
  updateClubPills();
  window.history.replaceState(null, '', shareUrl());
}

/** Doplní na server registrace po letech, když chybí nebo je letošek starší než týden. */
async function loadRegistrations() {
  if (state.registrationsAsked) return;
  state.registrationsAsked = true;
  try {
    let changed = false;
    for (let more = true; more;) {
      const { synced, remaining } = await api({ action: 'registrations' });
      changed ||= Boolean(synced);
      more = Boolean(synced) && remaining > 0;
    }
    if (changed) refresh();
  } catch (_) {
    // Bez nich graf funguje dál, jen se nespojí čáry po změně oddílu.
  }
}

/** Místa v čáře, kde se změnil oddíl. */
function clubChanges(clubs) {
  const known = clubs.map((club, i) => ({ club, i })).filter(({ club }) => club);
  return known.filter(({ club }, k) => k > 0 && club !== known[k - 1].club);
}

/** @param {number} waits kolikrát po sobě se zbývající měsíce nehnuly */
async function refresh(waits = 0, lastRemaining = Infinity) {
  const first = lastRemaining === Infinity;
  const thisLoad = ++state.chartLoadId;
  window.history.replaceState(null, '', shareUrl());

  if (!state.athletes.length) {
    state.series = [];
    $('results').classList.remove('loading');
    showStatus('');
    draw();
    return;
  }

  const { from, to } = getRange();
  if (first) $('results').classList.add('loading');
  const slow = setTimeout(() => { if (first) showStatus('Načítám…'); }, 800);

  try {
    const data = await api({
      action: 'series', type_id: state.typeId, from: `${from}-01`, to: `${to}-01`,
      reg_nos: state.athletes.map((a) => a.reg_no).join(','),
    });
    if (thisLoad !== state.chartLoadId) return;
    if (data.error) {
      showStatus(data.error);
      return;
    }
    // Chybějící měsíce stahuje server po částech, graf se mezitím doplňuje.
    const left = data.remaining || 0;
    const stuck = left < lastRemaining ? 0 : waits + 1;
    if (left && stuck < 5) {
      showStatus(`Stahuji starší žebříčky z ORISu, ještě chybí ${left}. Příště už budou hned.`);
      setTimeout(() => { if (thisLoad === state.chartLoadId) refresh(stuck, left); }, 1500);
    } else {
      showStatus(left ? 'ORIS teď některé měsíce neposílá, zkuste to prosím později.' : '');
    }
    state.months = (data.dates || []).map((d) => d.slice(0, 7));

    useCurrentRegs(data.series || []);
    const byReg = new Map((data.series || []).map((s) => [s.reg_no, s]));

    state.series = state.athletes.map((a) => {
      const ranks = byReg.get(a.reg_no)?.data || state.months.map(() => null);
      const known = ranks.filter((r) => r !== null);
      return {
        reg: a.reg_no,
        name: a.name,
        color: colorOf(a),
        gender: genderOf(a.reg_no),
        ranks,
        clubs: byReg.get(a.reg_no)?.clubs || [],
        moves: clubChanges(byReg.get(a.reg_no)?.clubs || []),
        now: ranks[ranks.length - 1] ?? null,
        // Kladná změna = posun nahoru od prvního umístění v období.
        change: known.length > 1 && ranks[ranks.length - 1] !== null ? known[0] - ranks[ranks.length - 1] : null,
      };
    });
    draw();
    if (data.registrations_due && !left) loadRegistrations();
  } catch (err) {
    if (thisLoad !== state.chartLoadId) return;
    console.error(err);
    showStatus('Server neodpověděl, zkuste to prosím znovu.');
  } finally {
    clearTimeout(slow);
    if (thisLoad === state.chartLoadId) $('results').classList.remove('loading');
  }
}

function draw() {
  const genders = new Set(state.series.map((s) => s.gender));
  const mixed = genders.size > 1;
  if (!mixed) state.gender = 'A';
  $('genderFilter').classList.toggle('hidden', !mixed);
  document.querySelectorAll('[data-gender]').forEach((b) => {
    b.classList.toggle('active', b.dataset.gender === state.gender);
    b.setAttribute('aria-pressed', b.dataset.gender === state.gender);
  });
  $('mixedNote').classList.toggle('hidden', !mixed || state.gender !== 'A');
  $('keepLabel').classList.toggle('hidden', !state.athletes.length);

  const visible = state.series.filter((s) => state.gender === 'A' || s.gender === state.gender);
  const hasData = visible.some((s) => s.ranks.some((r) => r !== null));
  $('results').classList.toggle('empty', !hasData);
  $('emptyNote').textContent = state.athletes.length
    ? 'Nikdo z vybraných v tomhle období ranking neměl. Zkuste delší období nebo druhý typ rankingu.'
    : 'Vyhledejte závodníka, načtěte oddíl, nebo začněte s TOP 10.';

  renderTable(visible);
  $('tableCard').classList.toggle('hidden', !state.athletes.length);
  $('moveNote').classList.toggle('hidden', !visible.some((s) => s.moves.length));
  if (!hasData) return;
  try {
    renderChart(visible);
  } catch (err) {
    console.error(err);
    showStatus('Graf se nepodařilo vykreslit, pořadí najdete v tabulce. Zkuste obnovit stránku.');
  }
}

/* Zvýraznění: najetí myší, nebo klepnutí, které drží. */

/** Kdo je filtrem schovaný, ten ostatní nezašedí. */
function activeReg() {
  const reg = state.hovered ?? state.pinned;
  const s = state.series.find((x) => x.reg === reg);
  return s && (state.gender === 'A' || s.gender === state.gender) ? reg : null;
}

function highlight() {
  state.chart?.update('none');
  $('tableBody').querySelectorAll('tr').forEach((tr) => {
    tr.classList.toggle('highlighted', tr.dataset.reg === activeReg());
  });
}

function hover(regNo) {
  if (state.hovered === regNo) return;
  state.hovered = regNo;
  highlight();
}

function togglePin(regNo) {
  state.pinned = state.pinned === regNo ? null : regNo;
  state.hovered = null;
  highlight();
}

/* ---------- Tabulka ---------- */

function changeCell(change) {
  if (change === null) return '<span class="note">–</span>';
  if (change === 0) return '<span class="note">beze změny</span>';
  return change > 0
    ? `<span class="up">▲ ${change}</span>`
    : `<span class="down">▼ ${-change}</span>`;
}

/** Při delším období by tabulka měla přes sto sloupců, stačí konec každé sezony. */
function tableColumns() {
  const all = state.months.map((m, i) => ({ i, text: `${monthShort(m)}${newYear(i) ? ` ${m.slice(0, 4)}` : ''}` }));
  if (!isLong()) return all;
  return all.filter(({ i }) => i === all.length - 1 || newYear(i + 1))
    .map(({ i }) => ({ i, text: state.months[i].slice(0, 4) }));
}

function renderTable(list) {
  const columns = tableColumns();
  $('tableTitle').textContent = isLong() ? 'Umístění na konci sezony' : 'Umístění po měsících';
  const { key, dir } = state.sort;
  const sorted = [...list].sort((a, b) => {
    if (key === 'name') {
      const surname = (s) => s.name.split(' ').slice(1).join(' ') || s.name;
      return dir * surname(a).localeCompare(surname(b), 'cs');
    }
    if (a[key] === null || b[key] === null) return (a[key] === null) - (b[key] === null);
    return dir * (a[key] - b[key]);
  });
  const head = (k, text) => `<th aria-sort="${key === k ? (dir > 0 ? 'ascending' : 'descending') : 'none'}"><button type="button" data-sort="${k}">${text}</button></th>`;

  $('tableHead').innerHTML = `<tr>${head('name', 'Závodník')}${head('now', currentType().to ? 'Naposledy' : 'Teď')}${head('change', 'Změna')}
    ${columns.map((c) => `<th class="month">${c.text}</th>`).join('')}
    <th><span class="sr-only">Odebrat</span></th></tr>`;

  $('tableBody').innerHTML = sorted.map((s) => `
    <tr data-reg="${escapeHtml(s.reg)}" class="${s.reg === activeReg() ? 'highlighted' : ''}">
      <td><button type="button" class="row-name" title="Zvýraznit v grafu"><span class="color-dot" style="background:${s.color}"></span><span>${escapeHtml(s.name)}</span> <small>${escapeHtml(s.reg)}</small></button></td>
      <td class="now">${s.now === null ? '–' : `${s.now}.`}</td>
      <td>${changeCell(s.change)}</td>
      ${columns.map(({ i }) => `<td class="month">${s.ranks[i] === null ? '–' : `${s.ranks[i]}.`}</td>`).join('')}
      <td class="last"><button type="button" class="remove" aria-label="Odebrat: ${escapeHtml(s.name)}" title="Odebrat">×</button></td>
    </tr>`).join('');
}

$('tableHead').addEventListener('click', (e) => {
  const key = e.target.closest('[data-sort]')?.dataset.sort;
  if (!key) return;
  // U změny jsou první ti, kdo se nejvíc zlepšili.
  state.sort = state.sort.key === key ? { key, dir: -state.sort.dir } : { key, dir: key === 'change' ? -1 : 1 };
  draw();
});

$('tableBody').addEventListener('click', (e) => {
  const reg = e.target.closest('tr')?.dataset.reg;
  if (!reg) return;
  if (e.target.closest('.remove')) removeAthletes([reg]);
  else togglePin(reg);
});
$('tableBody').addEventListener('pointerover', (e) => {
  if (e.pointerType === 'mouse') hover(e.target.closest('tr')?.dataset.reg ?? null);
});
$('tableBody').addEventListener('pointerleave', () => hover(null));

/* ---------- Graf ---------- */

/** Popisky osy: kulatá čísla, která se vejdou, nejdřív 1, 5, 2, 3 × 10ⁿ. */
function rankTicks(scale) {
  const ticks = [];
  [1, 5, 2, 3, 7, 4, 6, 8, 9, 1.5, 2.5].forEach((m) => {
    [1, 10, 100, 1000].forEach((p) => {
      const v = m * p;
      if (!Number.isInteger(v) || v < scale.min || v > scale.max) return;
      const y = scale.getPixelForValue(v);
      if (ticks.every((t) => Math.abs(scale.getPixelForValue(t) - y) >= 26)) ticks.push(v);
    });
  });
  return ticks.sort((a, b) => a - b);
}

/** Jména na konci čar, pořadí u zvýrazněného a předěly mezi sezonami. */
const labelsPlugin = {
  id: 'labels',

  beforeDatasetsDraw({ ctx, chartArea, scales }) {
    ctx.save();
    ctx.strokeStyle = isLong() ? GRID : '#b9b9b3';
    state.months.forEach((_, i) => {
      if (!i || !newYear(i)) return;
      const x = Math.round((scales.x.getPixelForValue(i - 1) + scales.x.getPixelForValue(i)) / 2) + 0.5;
      ctx.beginPath();
      ctx.moveTo(x, chartArea.top);
      ctx.lineTo(x, chartArea.bottom);
      ctx.stroke();
    });
    ctx.restore();
  },

  afterDatasetsDraw(chart) {
    const { ctx, chartArea } = chart;
    const active = activeReg();
    const GAP = 15;

    const all = chart.data.datasets.map((ds, i) => {
      const last = ds.series.ranks.findLastIndex((r) => r !== null);
      if (last === -1) return null;
      const point = chart.getDatasetMeta(i).data[last];
      // Kdo už v rankingu není, má u jména měsíc posledního umístění.
      const until = last < state.months.length - 1 ? ` (${isLong() ? state.months[last].slice(0, 4) : monthShort(state.months[last])})` : '';
      return { s: ds.series, text: `${ds.series.ranks[last]}. ${shortName(ds.series.name)}${until}`, x: point.x, y: point.y, active: ds.series.reg === active };
    }).filter(Boolean);

    // Když se nevejdou všichni, popíšou se barevní a zvýrazněný.
    const room = Math.floor((chartArea.bottom - chartArea.top) / GAP);
    const labels = (all.length <= room ? all : all.filter((l) => l.active || l.s.color !== GRAY)).sort((a, b) => a.y - b.y);

    // Rozestrčit popisky pod sebe a spodek dorovnat zpátky do grafu.
    labels.forEach((l, i) => { l.ty = i ? Math.max(l.y, labels[i - 1].ty + GAP) : Math.max(l.y, chartArea.top + 6); });
    for (let i = labels.length - 1, floor = chartArea.bottom; i >= 0; i--, floor -= GAP) {
      labels[i].ty = Math.min(labels[i].ty, floor);
      floor = Math.min(floor, labels[i].ty);
    }

    ctx.save();
    ctx.textBaseline = 'middle';
    ctx.lineJoin = 'round';
    const tx = chartArea.right + 22;
    labels.forEach((l) => {
      ctx.globalAlpha = active && !l.active ? 0.35 : 1;
      ctx.strokeStyle = l.active && l.s.color === GRAY ? INK : l.s.color;
      ctx.lineWidth = 1.5;
      ctx.beginPath();
      ctx.moveTo(l.x + 6, l.y);
      if (l.x < chartArea.right - 1) ctx.lineTo(chartArea.right, l.y);
      ctx.lineTo(tx - 4, l.ty);
      ctx.stroke();
      ctx.fillStyle = INK;
      ctx.font = `${l.active ? 700 : 500} 12px ${CHART_FONT}`;
      ctx.fillText(l.text, tx, l.ty, chart.width - tx);
    });

    // Změna oddílu: kroužek na čáře, zkratka nového oddílu jen tam, kde nepřekáží.
    ctx.textAlign = 'center';
    chart.data.datasets.forEach((ds, i) => {
      const isActive = ds.series.reg === active;
      ds.series.moves.forEach((move) => {
        const pt = chart.getDatasetMeta(i).data[move.i];
        ctx.globalAlpha = active && !isActive ? 0.25 : 1;
        ctx.beginPath();
        ctx.arc(pt.x, pt.y, 5, 0, 2 * Math.PI);
        ctx.fillStyle = '#fff';
        ctx.fill();
        ctx.lineWidth = 2.5;
        ctx.strokeStyle = isActive && ds.series.color === GRAY ? INK : ds.series.color;
        ctx.stroke();
        if (!isActive && chart.data.datasets.length > 3) return;
        const y = pt.y + 17 > chartArea.bottom ? pt.y - 28 : pt.y + 17;
        ctx.font = `700 11px ${CHART_FONT}`;
        ctx.lineWidth = 4;
        ctx.strokeStyle = '#fff';
        ctx.fillStyle = INK;
        ctx.strokeText(move.club, pt.x, y);
        ctx.fillText(move.club, pt.x, y);
      });
    });

    // Čísla u bodů jen tam, kde nepřekážejí: u zvýrazněného, nebo když je v grafu jediný.
    ctx.globalAlpha = 1;
    ctx.textAlign = 'center';
    ctx.font = `700 12px ${CHART_FONT}`;
    ctx.lineWidth = 4;
    ctx.strokeStyle = '#fff';
    ctx.fillStyle = INK;
    chart.data.datasets.forEach((ds, i) => {
      if (ds.series.reg !== active && chart.data.datasets.length > 1) return;
      const gap = isLong() ? 60 : 26;
      let lastX = -Infinity;
      chart.getDatasetMeta(i).data.forEach((pt, j) => {
        const rank = ds.series.ranks[j];
        if (rank === null || pt.x - lastX < gap) return;
        lastX = pt.x;
        ctx.textAlign = j ? 'center' : 'left'; // první číslo by lezlo do osy
        const y = pt.y - 14 < chartArea.top - 12 ? pt.y + 15 : pt.y - 14;
        ctx.strokeText(`${rank}.`, pt.x, y);
        ctx.fillText(`${rank}.`, pt.x, y);
      });
    });
    ctx.restore();
  },
};

function renderChart(list) {
  const known = list.flatMap((s) => s.ranks.filter((r) => r !== null));
  // Aspoň trochu rozsahu, ať malé posuny nevypadají jako velké skoky.
  const min = Math.max(0.88, Math.min(...known) / 1.12);
  const max = Math.max(Math.max(...known) * 1.12, min * 2);

  const isActive = (c) => c.dataset.series.reg === activeReg();
  const ink = (c) => {
    const { color } = c.dataset.series;
    if (isActive(c)) return color === GRAY ? INK : color;
    return activeReg() ? `${color}40` : color;
  };

  const compact = $('rankingChart').parentElement.clientWidth < 560;
  state.chart?.destroy();
  state.chart = new Chart($('rankingChart'), {
    type: 'line',
    data: {
      labels: state.months,
      datasets: list.map((s) => ({ series: s, data: s.ranks })),
    },
    plugins: [labelsPlugin],
    options: {
      responsive: true,
      maintainAspectRatio: false,
      animation: false,
      layout: { padding: { top: 14, right: compact ? 122 : 175 } },
      interaction: { mode: 'nearest', intersect: false },
      onHover: (e, items) => {
        if (e.type === 'click' || e.native?.type.startsWith('touch')) return;
        hover(items.length ? state.chart.data.datasets[items[0].datasetIndex].series.reg : null);
      },
      onClick: (e, items) => {
        if (items.length) togglePin(state.chart.data.datasets[items[0].datasetIndex].series.reg);
      },
      datasets: {
        line: {
          borderColor: ink,
          backgroundColor: ink,
          borderWidth: (c) => (isActive(c) ? 4 : 2),
          pointRadius: (c) => (isLong() ? 0 : isActive(c) ? 5 : c.dataset.series.color === GRAY ? 0 : 3),
          pointHoverRadius: 6,
          pointHitRadius: 12,
          tension: 0,
          spanGaps: false,
        },
      },
      plugins: {
        legend: { display: false },
        colors: { enabled: false }, // jinak knihovna přebije barvy vlastními
        tooltip: {
          backgroundColor: INK,
          cornerRadius: 0,
          padding: 10,
          displayColors: false,
          callbacks: {
            title: (items) => items[0]?.dataset.series.name ?? '',
            label: (c) => `${monthLong(state.months[c.dataIndex])}: ${c.dataset.series.ranks[c.dataIndex]}. místo (${c.dataset.series.clubs[c.dataIndex]})`,
          },
        },
      },
      scales: {
        x: {
          grid: { display: false },
          border: { color: '#c2c2bc' },
          afterBuildTicks: (scale) => {
            // Rok 2020 měl jen dva žebříčky, jeho popisek by se překrýval s dalším rokem.
            const short = (i) => [1, 2, 3].some((d) => i + d < state.months.length && newYear(i + d));
            if (isLong()) scale.ticks = scale.ticks.filter((t) => newYear(t.value) && !short(t.value));
          },
          ticks: {
            maxRotation: 0,
            autoSkipPadding: 14,
            callback: (value) => {
              const m = state.months[value];
              if (isLong()) return m.slice(0, 4);
              return newYear(value) ? [monthShort(m), m.slice(0, 4)] : monthShort(m);
            },
          },
        },
        y: {
          // Logaritmická osa: na čele jde o jednotky míst, dál o desítky a stovky.
          type: 'logarithmic',
          reverse: true,
          min,
          max,
          grid: { color: GRID },
          border: { display: false },
          afterBuildTicks: (scale) => { scale.ticks = rankTicks(scale).map((value) => ({ value })); },
          ticks: { callback: (v) => `${v}.`, autoSkip: false },
        },
      },
    },
  });
}

$('rankingChart').addEventListener('mouseleave', () => hover(null));

let resizeTimer;
let lastWidth = window.innerWidth;
window.addEventListener('resize', () => {
  if (window.innerWidth === lastWidth) return;
  lastWidth = window.innerWidth;
  clearTimeout(resizeTimer);
  resizeTimer = setTimeout(draw, 150);
});

/* ---------- Start ---------- */

(async function init() {
  readUrl();
  try {
    await loadTypes();
  } catch (_) {
    showStatus('Server neodpověděl, zkuste to prosím znovu.');
    return;
  }
  // Při první návštěvě ukázat rovnou něco živého místo prázdného grafu.
  if (!state.athletes.length) {
    state.athletes = await loadTop10('M');
    assignColors();
  }
  await refresh();
  document.fonts?.ready.then(() => state.chart?.update('none'));
})();
