const API = './api/generate.php';
const PASSPHRASE_KEY = 'ribalta:ai-passphrase';
const MIN_CHARACTERS = 2;
const MAX_CHARACTERS = 8;
const POLL_MS = 3000;
const GIVE_UP_MS = 12 * 60 * 1000;

function initGenerateForm() {
  const select = document.getElementById('g-count');
  for (let n = MIN_CHARACTERS; n <= MAX_CHARACTERS; n++) {
    select.add(new Option(n, n, n === 3, n === 3));
  }
  select.addEventListener('change', syncGenerateCharacters);
  syncGenerateCharacters();
  document.getElementById('g-passphrase').value = localStorage.getItem(PASSPHRASE_KEY) || '';
}

// One optional row per character: rows are added or removed at the end.
function syncGenerateCharacters() {
  const count = Number(document.getElementById('g-count').value);
  const list = document.getElementById('g-characters');
  while (list.children.length > count) list.lastElementChild.remove();
  while (list.children.length < count) {
    const n = list.children.length + 1;
    const row = document.createElement('div');
    row.className = 'character-row';
    row.innerHTML = `
      <input class="g-name" type="text" maxlength="80" placeholder="Personaggio ${n}: nome" aria-label="Nome del personaggio ${n}">
      <textarea class="g-desc" rows="2" maxlength="500" placeholder="Descrizione" aria-label="Descrizione del personaggio ${n}"></textarea>
    `;
    list.appendChild(row);
  }
}

function newJobId() {
  return [...crypto.getRandomValues(new Uint8Array(16))]
    .map(b => b.toString(16).padStart(2, '0')).join('');
}

function setGenerateStatus(text, isError = false) {
  const el = document.getElementById('generate-status');
  el.textContent = text;
  el.classList.toggle('hidden', !text);
  el.classList.toggle('error', isError);
}

// The server finishes and saves even if our connection drops (locked phone,
// proxy timeout): in that case ask for the outcome until it is there.
async function waitForJob(job) {
  const deadline = Date.now() + GIVE_UP_MS;
  while (Date.now() < deadline) {
    await new Promise(resolve => setTimeout(resolve, POLL_MS));
    let res, data;
    try {
      res = await fetch(`${API}?job=${job}`);
      data = await res.json();
    } catch (e) { continue; }   // still offline
    if (res.status === 404) throw new Error('La richiesta non è arrivata al server: riprova.');
    if (data.status === 'done') return data.id;
    if (data.status === 'error') throw new Error(data.error);
  }
  throw new Error('Non ho ricevuto risposta. Controlla fra poco nella cartella «AI».');
}

async function requestGeneration(body) {
  let data;
  try {
    const res = await fetch(API, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(body),
    });
    data = await res.json();
  } catch (e) {
    return waitForJob(body.job);
  }
  if (data.error) throw new Error(data.error);
  return data.id;
}

async function onGenerate(e) {
  e.preventDefault();
  document.getElementById('generate-result').classList.add('hidden');
  const passphrase = document.getElementById('g-passphrase').value;
  const body = {
    job: newJobId(),
    passphrase,
    description: document.getElementById('g-description').value.trim(),
    num_characters: Number(document.getElementById('g-count').value),
    characters: [...document.getElementById('g-characters').children].map(row => ({
      name: row.querySelector('.g-name').value.trim(),
      description: row.querySelector('.g-desc').value.trim(),
    })).filter(c => c.name || c.description),
  };

  document.getElementById('generate-fields').disabled = true;
  const start = Date.now();
  const tick = () => {
    const s = Math.floor((Date.now() - start) / 1000);
    const time = `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;
    setGenerateStatus(`Claude sta scrivendo… ${time}. Di solito servono alcuni minuti. Puoi anche tornare alla home: ti avviso quando è pronto.`);
  };
  AiJobs.add(body.job); // if this page is left, the other pages announce the result
  tick();
  const timer = setInterval(tick, 1000);
  try {
    const id = await requestGeneration(body);
    localStorage.setItem(PASSPHRASE_KEY, passphrase);
    setGenerateStatus('');
    showResult(id, body.job);
  } catch (err) {
    setGenerateStatus(err.message, true);
    AiJobs.remove(body.job);
  } finally {
    clearInterval(timer);
    document.getElementById('generate-fields').disabled = false;
  }
}

function showResult(id, job) {
  const play = document.getElementById('result-play');
  const edit = document.getElementById('result-edit');
  play.href = `./index.html?script=${id}`;
  edit.href = `./editor.html?script=${id}`;
  // Until the script is opened, the other pages can still announce it.
  play.onclick = edit.onclick = () => AiJobs.remove(job);
  const el = document.getElementById('generate-result');
  el.classList.remove('hidden');
  el.scrollIntoView({ block: 'center', behavior: 'smooth' });
}

document.getElementById('generate-form').addEventListener('submit', onGenerate);
initGenerateForm();

// The page is linked from the home and from the editor: go back where you came from.
if (document.referrer.includes('/editor.html')) {
  const back = document.getElementById('back-link');
  back.href = './editor.html';
  back.textContent = '← Torna all’editor';
}
