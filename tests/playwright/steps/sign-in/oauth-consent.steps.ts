// Consent on /oauth/authorize for a client that registered itself (RFC 7591)
// and its answer reaching the client's redirect URI.
import { createHash, randomBytes } from 'node:crypto';
import { createServer, type Server } from 'node:http';
import type { AddressInfo } from 'node:net';
import type { APIResponse, Request } from '@playwright/test';
import { createBdd } from 'playwright-bdd';
import { test, expect } from '../../bdd.fixtures';

const { Given, When, Then, After } = createBdd(test);

const base64url = (bytes: Buffer): string => bytes.toString('base64url');

let listener: Server | undefined;
/** Requests the loopback listener received, as `<METHOD> <path?query>`. */
let received: { method: string; url: URL }[] = [];
let client: { id: string; redirectUri: string; registrationToken: string; registrationUri: string } | undefined;
let state = '';
let verifier = '';
let consentPost: Request | undefined;
/** The consent POST's own response, fetched in Node: WebKit does not report it for a redirect the page never loads. */
let consentResponse: APIResponse | undefined;
let callbackUrl: URL | undefined;

async function register(page: import('@playwright/test').Page, redirectUri: string): Promise<void> {
  // An https or custom-scheme URI never resolves in a test; the browser must not leave for it.
  if (redirectUri.startsWith('https://')) {
    await page.route(`${new URL(redirectUri).origin}/**`, (route) => route.fulfill({ status: 200, body: 'ok' }));
  }
  let response!: APIResponse;
  // The deployed limit (10 r/m, burst 5 per IP) answers 429 when browsers register in parallel;
  // a 6 s interval waits for one refill, as a real client would.
  await expect(async () => {
    response = await page.request.post('/oauth/register', {
      data: {
        client_name: 'e2e consent client',
        redirect_uris: [redirectUri],
        grant_types: ['authorization_code', 'refresh_token'],
        response_types: ['code'],
        token_endpoint_auth_method: 'none',
        scope: 'bb:session',
      },
    });
    expect(response.status()).not.toBe(429);
  }).toPass({ intervals: [6000], timeout: 45000 });
  expect(response.status(), await response.text()).toBe(201);
  const body = await response.json();
  client = {
    id: body.client_id,
    redirectUri,
    registrationToken: body.registration_access_token,
    registrationUri: body.registration_client_uri,
  };
}

After({ tags: '@feature:oauth-consent' }, async ({ request }) => {
  await new Promise<void>((resolve) => (listener ? listener.close(() => resolve()) : resolve()));
  if (client?.registrationUri && client.registrationToken) {
    await request.delete(client.registrationUri, { headers: { Authorization: `Bearer ${client.registrationToken}` } });
  }
  listener = undefined;
  client = undefined;
  consentPost = undefined;
  consentResponse = undefined;
  callbackUrl = undefined;
  received = [];
});

Given('an OAuth client registered itself with a loopback redirect URI', async ({ page }) => {
  // Port 0: every worker gets its own free port.
  listener = createServer((req, res) => {
    received.push({ method: req.method ?? '', url: new URL(req.url ?? '/', 'http://127.0.0.1') });
    res.writeHead(200, { 'Content-Type': 'text/plain' }).end('signed in');
  });
  await new Promise<void>((resolve) => listener!.listen(0, '127.0.0.1', resolve));
  const { port } = listener.address() as AddressInfo;
  await register(page, `http://127.0.0.1:${port}/callback`);
});

Given('an OAuth client registered itself with the redirect URI {string}', async ({ page }, redirectUri: string) => {
  await register(page, redirectUri);
});

async function openAuthorizationRequest(page: import('@playwright/test').Page, scope: string): Promise<void> {
  state = base64url(randomBytes(16));
  verifier = base64url(randomBytes(32));
  const query = new URLSearchParams({
    response_type: 'code',
    client_id: client!.id,
    redirect_uri: client!.redirectUri,
    scope,
    state,
    code_challenge: base64url(createHash('sha256').update(verifier).digest()),
    code_challenge_method: 'S256',
  });
  await page.goto(`/oauth/authorize?${query}`);
  await expect(page.getByRole('button', { name: 'Allow' })).toBeVisible();
}

When("I open the client's authorization request", async ({ page }) => {
  await openAuthorizationRequest(page, 'bb:session');
});

When("I open the client's authorization request for every advertised scope", async ({ page }) => {
  // A dynamically registered client may copy the discovery document's scope list as is.
  const metadata = await page.request.get('/.well-known/oauth-authorization-server');
  expect(metadata.status()).toBe(200);
  const scopes: string[] = (await metadata.json()).scopes_supported;
  expect(scopes).toContain('bb:session');
  await openAuthorizationRequest(page, scopes.join(' '));
});

When('I answer the consent with {string}', async ({ page }, answer: string) => {
  // A loopback client must see the browser follow the 302 on its own. For any other redirect URI
  // the browser's own POST is sent unchanged and its response kept, because WebKit reports none
  // for a redirect the page never loads; the page gets an empty answer.
  const loopback = client!.redirectUri.startsWith('http://127.0.0.1:');
  let answered!: (result: APIResponse | Error) => void;
  const fetched = new Promise<APIResponse | Error>((resolve) => (answered = resolve));
  if (!loopback) {
    await page.route(
      (url) => url.pathname === '/oauth/authorize',
      async (route) => {
        if (route.request().method() !== 'POST') return route.fallback();
        try {
          const response = await route.fetch({ maxRedirects: 0 });
          await route.fulfill({ status: 200, body: '' });
          answered(response);
        } catch (error) {
          answered(error instanceof Error ? error : new Error(String(error)));
        }
      },
    );
  }
  const post = page.waitForRequest(
    (r) => r.method() === 'POST' && new URL(r.url()).pathname === '/oauth/authorize',
  );
  await page.getByRole('button', { name: answer }).click();
  consentPost = await post;
  if (loopback) return;
  const result = await fetched;
  if (result instanceof Error) throw result;
  consentResponse = result;
});

Then('the consent was submitted as a whole page', async () => {
  // A boosted (htmx) submit is an XHR, which cannot follow a redirect to another origin.
  expect(await consentPost!.headerValue('hx-request')).toBeNull();
  expect(consentPost!.isNavigationRequest()).toBe(true);
});

async function arriveAtRedirectUri(page: import('@playwright/test').Page): Promise<URL> {
  await page.waitForURL((url) => url.href.startsWith(client!.redirectUri), { timeout: 10000 });
  const url = new URL(page.url());
  expect(received.map((r) => `${r.method} ${r.url.pathname}`)).toContain('GET /callback');
  return url;
}

Then(
  "the browser arrives at the client's redirect URI with a code and the original state",
  async ({ page }) => {
    callbackUrl = await arriveAtRedirectUri(page);
    expect(callbackUrl.searchParams.get('code')).toBeTruthy();
    expect(callbackUrl.searchParams.get('state')).toBe(state);
  },
);

Then(
  "the browser arrives at the client's redirect URI with the error {string} and the original state",
  async ({ page }, error: string) => {
    const url = await arriveAtRedirectUri(page);
    expect(url.searchParams.get('error')).toBe(error);
    expect(url.searchParams.get('code')).toBeNull();
    expect(url.searchParams.get('state')).toBe(state);
  },
);

Then('the client exchanges the code for an access token', async ({ request }) => {
  const response = await request.post('/oauth/token', {
    form: {
      grant_type: 'authorization_code',
      code: callbackUrl!.searchParams.get('code')!,
      redirect_uri: client!.redirectUri,
      client_id: client!.id,
      code_verifier: verifier,
    },
  });
  expect(response.status(), await response.text()).toBe(200);
  expect((await response.json()).access_token).toBeTruthy();
});

Then(
  "the consent redirects to the client's redirect URI with a code and the original state",
  async () => {
    expect(consentResponse?.status()).toBe(302);
    const location = new URL(consentResponse!.headers()['location'] ?? '');
    expect(`${location.protocol}//${location.host}${location.pathname}`).toBe(client!.redirectUri);
    expect(location.searchParams.get('code')).toBeTruthy();
    expect(location.searchParams.get('state')).toBe(state);
  },
);
