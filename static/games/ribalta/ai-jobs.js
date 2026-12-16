// Notifies the end of an AI generation on any Ribalta page. genera.js records
// the job in localStorage; here we ask the server about it until there is an
// outcome, and keep the notice on screen until the user acts on it.
// Loaded by index.html, editor.html and genera.html.
const AiJobs = (() => {
  const KEY = 'ribalta:ai-jobs';
  const API = './api/generate.php';
  const POLL_MS = 5000;
  const ARRIVAL_MS = 60 * 1000;       // a job unknown to the server after this never arrived
  const GIVE_UP_MS = 15 * 60 * 1000;  // still running after this: the server was cut off

  const notices = new Map();  // job -> element on screen
  let ownJob = null;          // followed by genera.js itself: no notice needed
  let busy = false;

  function load() {
    try { return JSON.parse(localStorage.getItem(KEY)) || []; }
    catch (e) { return []; }
  }
  function save(jobs) {
    if (jobs.length) localStorage.setItem(KEY, JSON.stringify(jobs));
    else localStorage.removeItem(KEY);
  }

  function add(job) {
    if (ownJob) remove(ownJob); // its outcome was already shown on this page
    ownJob = job;
    save([...load(), { job, started: Date.now() }]);
  }
  function remove(job) {
    save(load().filter(j => j.job !== job));
    if (notices.has(job)) { notices.get(job).remove(); notices.delete(job); }
  }

  function notify(job, text, scriptId) {
    let box = document.getElementById('ai-notices');
    if (!box) {
      box = document.createElement('div');
      box.id = 'ai-notices';
      box.setAttribute('role', 'status');
      document.body.appendChild(box);
    }
    const el = document.createElement('div');
    el.className = 'ai-notice';
    const p = document.createElement('p');
    p.textContent = text;
    el.appendChild(p);
    if (scriptId) {
      [['Gioca', 'index', 'button'], ['Modifica', 'editor', 'button secondary']].forEach(([label, page, cls]) => {
        const a = document.createElement('a');
        a.className = cls;
        a.href = `./${page}.html?script=${scriptId}`;
        a.textContent = label;
        a.addEventListener('click', () => remove(job));
        el.appendChild(a);
      });
    }
    const close = document.createElement('button');
    close.className = 'ai-notice-close';
    close.setAttribute('aria-label', 'Chiudi');
    close.textContent = '✕';
    close.addEventListener('click', () => remove(job));
    el.appendChild(close);
    box.appendChild(el);
    notices.set(job, el);
  }

  async function check({ job, started }) {
    const res = await fetch(`${API}?job=${job}`);
    const data = await res.json();
    const age = Date.now() - started;
    if (data.status === 'done') {
      notify(job, data.title ? `✨ «${data.title}» è pronto!` : '✨ Il tuo copione è pronto!', data.id);
    } else if (data.status === 'error') {
      notify(job, `Il copione non è riuscito. ${data.error}`);
    } else if (res.status === 404 && age > ARRIVAL_MS) {
      notify(job, 'La richiesta del copione non è arrivata al server: riprova.');
    } else if (data.status === 'running' && age > GIVE_UP_MS) {
      notify(job, 'La generazione del copione si è interrotta: riprova.');
    }
  }

  async function tick() {
    const jobs = load();
    [...notices.keys()].filter(job => !jobs.some(j => j.job === job)).forEach(remove); // closed in another tab
    // Only on the opening screen: never in the middle of a scene or of unsaved edits.
    // (styles.css hides the notices already shown in the same situation.)
    const home = document.querySelector('#view-scripts, #editor-list');
    if (busy || (home && home.classList.contains('hidden'))) return;
    busy = true;
    for (const j of jobs) {
      if (j.job === ownJob || notices.has(j.job)) continue;
      try { await check(j); } catch (e) { /* offline: next round */ }
    }
    busy = false;
    // genera.html: a script asked for earlier is still being written
    const pending = document.getElementById('ai-pending');
    if (pending) {
      pending.classList.toggle('hidden', !load().some(j => j.job !== ownJob && !notices.has(j.job)));
    }
  }

  tick();
  setInterval(tick, POLL_MS);
  return { add, remove };
})();
