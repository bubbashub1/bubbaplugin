(() => {
  const panel = document.getElementById('bhIndividualHealth');
  const id = Number(new URLSearchParams(location.search).get('id'));
  if (!panel || !Number.isSafeInteger(id) || id < 1) return;
  const status = panel.querySelector('[data-health-status]');
  const list = panel.querySelector('[data-health-findings]');
  const run = panel.querySelector('[data-health-run]');
  const refresh = panel.querySelector('[data-health-refresh]');
  const api = '/api/admin-listing-checker-run-one.php';
  let csrf = '';
  panel.hidden = false;
  async function request(options = {}) {
    const response = await fetch(api + '?id=' + encodeURIComponent(id), {credentials:'same-origin',cache:'no-store',...options});
    const data = await response.json();
    if (!response.ok || !data.ok) throw new Error(data.error || 'Could not check listing');
    return data;
  }
  async function load() {
    refresh.disabled = run.disabled = true;
    try {
      const data = await request();
      csrf = data.csrf;
      const q = data.queue;
      const headline = data.manual_queued ? 'Individual check queued.' : q?.status === 'failed' ? 'Latest check failed.' : q?.status === 'skipped' ? 'Latest check skipped.' : q?.last_checked_at ? 'Last check completed.' : 'No completed health check yet.';
      const last = q?.last_checked_at ? ' Last successful check: ' + q.last_checked_at + '.' : '';
      const wait = !data.enabled ? ' Health worker is disabled; queued requests will wait.' : data.paused ? ' Health worker is paused; queued requests will wait.' : data.another_queued ? ' Another individual check is already queued.' : '';
      status.textContent = headline + last + wait;
      list.replaceChildren();
      for (const finding of data.findings || []) {
        const li = document.createElement('li');
        li.textContent = String(finding.finding_type).replaceAll('_',' ') + ' — ' + String(finding.review_status).replaceAll('_',' ');
        list.append(li);
      }
      if (!list.childElementCount && q?.last_checked_at) {
        const li = document.createElement('li'); li.textContent = 'No outstanding saved findings.'; list.append(li);
      }
      run.disabled = Boolean(data.manual_queued || data.another_queued);
    } catch (error) { status.textContent = error.message; csrf = ''; }
    finally { refresh.disabled = false; }
  }
  run.addEventListener('click', async () => {
    if (!csrf) return;
    run.disabled = refresh.disabled = true;
    let queued = false;
    try {
      const data = await request({method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({id,csrf})});
      status.textContent = data.message; queued = true;
      await load();
    } catch (error) { status.textContent = error.message; }
    finally { refresh.disabled = false; if (!queued) run.disabled = false; }
  });
  refresh.addEventListener('click',load);
  load();
})();
