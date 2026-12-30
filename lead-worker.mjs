const { LEAD_QUEUE_URL, LEAD_QUEUE_SECRET, CRM_BASE_URL, CRM_TOKEN } = process.env;

function httpsUrl(value) {
  const url = new URL(value);
  if (url.protocol !== 'https:' || url.username || url.password || url.hash || url.search) {
    throw new Error('Expected an HTTPS URL without credentials, query or fragment');
  }
  return url;
}

async function post(url, secret, payload) {
  return fetch(url, {
    method: 'POST',
    redirect: 'error',
    signal: AbortSignal.timeout(8000),
    headers: {
      Authorization: 'Bearer ' + secret,
      'Content-Type': 'application/json',
    },
    body: JSON.stringify(payload),
  });
}

async function run() {
  if (LEAD_QUEUE_SECRET?.length < 32 || !LEAD_QUEUE_SECRET || !CRM_TOKEN?.trim()) {
    throw new Error('Missing queue secret or CRM token');
  }
  const queue = httpsUrl(LEAD_QUEUE_URL);
  const crm = httpsUrl(CRM_BASE_URL);
  crm.pathname = crm.pathname.replace(/\/+$/, '') + '/api/client/create';

  queue.searchParams.set('queue', 'claim');
  const claim = await post(queue, LEAD_QUEUE_SECRET, {});
  if (!claim.ok) throw new Error('Queue claim failed');
  const { lease, rows } = await claim.json();
  queue.searchParams.set('queue', 'ack');

  let failures = 0;
  for (const { id, payload } of rows) {
    try {
      const response = await post(crm, CRM_TOKEN.trim(), JSON.parse(payload));
      if (response.status !== 200) {
        await response.body?.cancel();
        throw new Error('CRM rejected the lead');
      }
      if ((await response.json())?.success !== true) {
        throw new Error('CRM did not confirm the lead');
      }
      const ack = await post(queue, LEAD_QUEUE_SECRET, { id, lease });
      if (ack.status !== 204) throw new Error('Queue acknowledgement failed');
    } catch {
      failures++;
      console.error('Lead delivery pending, id', id);
    }
  }
  if (failures) process.exitCode = 1;
}

run().catch(() => {
  console.error('Lead queue run failed');
  process.exitCode = 1;
});
