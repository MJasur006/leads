import { createServer } from 'node:http';

const { CRM_BASE_URL, CRM_TOKEN, CRM_OFFICE_CODE, SITE_ORIGIN, PORT = 3000 } = process.env;
if (!CRM_BASE_URL || !CRM_TOKEN?.trim() || !CRM_OFFICE_CODE?.trim() || !SITE_ORIGIN) {
  throw new Error('Set CRM_BASE_URL, CRM_TOKEN, CRM_OFFICE_CODE and SITE_ORIGIN.');
}
const crmUrl = new URL(CRM_BASE_URL.replace(/\/+$/, '') + '/api/client/create');
if (crmUrl.protocol !== 'https:') throw new Error('CRM_BASE_URL must use HTTPS.');

createServer(async (request, response) => {
  const end = status => response.writeHead(status).end();
  if (request.url !== '/leads') return end(404);
  if (request.headers.origin !== SITE_ORIGIN) return end(403);
  response.setHeader('Access-Control-Allow-Origin', SITE_ORIGIN);
  response.setHeader('Vary', 'Origin');
  response.setHeader('Cache-Control', 'no-store');

  if (request.method === 'OPTIONS') {
    response.setHeader('Access-Control-Allow-Methods', 'POST');
    response.setHeader('Access-Control-Allow-Headers', 'Content-Type');
    return end(204);
  }
  if (request.method !== 'POST') return end(405);
  if (request.headers['content-type']?.split(';')[0] !== 'application/json') return end(415);

  let data;
  try {
    let body = '';
    for await (const chunk of request.setEncoding('utf8')) {
      body += chunk;
      if (body.length > 4096) return end(413);
    }
    data = JSON.parse(body);
  } catch {
    return end(400);
  }

  if (data?.consent !== true || typeof data.agreement_to_marketing_checkbox !== 'boolean' ||
      typeof data.middle_name !== 'string' || data.middle_name.length > 100 ||
      !['first_name', 'last_name'].every(key =>
        typeof data[key] === 'string' && data[key].trim() && data[key].length <= 100) ||
      typeof data.email !== 'string' || data.email.length > 254 ||
      !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(data.email.trim()) ||
      typeof data.phone !== 'string' || data.phone.length > 30) return end(400);

  const phone = data.phone.replace(/[\s()-]/g, '');
  if (!/^\+?\d{9,15}$/.test(phone)) return end(400);

  const payload = {
    phone,
    email: data.email.trim(),
    last_name: data.last_name.trim(),
    first_name: data.first_name.trim(),
    middle_name: data.middle_name.trim(),
    agreement_to_marketing_checkbox: data.agreement_to_marketing_checkbox,
    type: CRM_OFFICE_CODE.trim(),
    utm_source: 'website'
  };

  try {
    const crm = await fetch(crmUrl, {
      method: 'POST',
      redirect: 'error',
      signal: AbortSignal.timeout(10000),
      headers: { Authorization: 'Bearer ' + CRM_TOKEN.trim(), 'Content-Type': 'application/json' },
      body: JSON.stringify(payload)
    });
    if (crm.status !== 200) {
      await crm.body?.cancel();
      console.error('CRM returned HTTP', crm.status);
      return end(crm.status === 400 ? 400 : 502);
    }
    return end((await crm.json())?.success === true ? 204 : 502);
  } catch {
    return end(502);
  }
}).listen(Number(PORT));
