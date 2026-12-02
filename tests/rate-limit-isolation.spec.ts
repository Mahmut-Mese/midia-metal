import { test, expect, API_BASE } from './support/fixtures';

test('HTTP login throttles remain active within a browser test', async ({ request }) => {
  for (let attempt = 0; attempt < 5; attempt++) {
    const response = await request.post(`${API_BASE}/customer/login`, {
      data: { email: 'missing-rate-limit-user@example.test', password: 'incorrect-password' },
    });
    expect(response.status()).toBe(401);
  }
  const blocked = await request.post(`${API_BASE}/customer/login`, {
    data: { email: 'asd@asd.com', password: '12345678' },
  });
  expect(blocked.status()).toBe(429);
  expect(blocked.headers()['x-ratelimit-limit']).toBe('5');
  expect(Number(blocked.headers()['retry-after'])).toBeGreaterThan(0);
});

test('a new browser test starts with a fresh login allowance', async ({ request }) => {
  // Anonymous admin/customer logins share Laravel's IP limiter. The preceding
  // test exhausted it; only per-test isolation restores this allowance.
  const response = await request.post(`${API_BASE.replace(/\/v1$/, '/admin')}/login`, {
    data: { email: 'admin@midiametal.com', password: 'password' },
  });
  expect(response.status()).toBe(200);
  expect(response.headers()['x-ratelimit-remaining']).toBe('4');
});
