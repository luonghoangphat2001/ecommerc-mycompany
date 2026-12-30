import { webcrypto } from 'crypto';
import { clearIdempotencyKey, getIdempotencyKey } from '../services/idempotencyKey';

const order = { email: 'buyer@example.com', items: [{ product_id: 1, qty: 1 }] };

describe('idempotencyKey', () => {
  beforeAll(() => {
    // jsdom does not provide the Web Crypto API that browsers have.
    Object.defineProperty(global, 'crypto', { value: webcrypto, configurable: true });
  });

  beforeEach(() => sessionStorage.clear());

  test('keeps the key while the same order is sent again', () => {
    const key = getIdempotencyKey(order);

    expect(key).toMatch(/^[0-9a-f]{32}$/);
    expect(getIdempotencyKey({ ...order })).toBe(key);
  });

  test('keeps the key after the page is reloaded', () => {
    const key = getIdempotencyKey(order);

    let keyAfterReload;
    jest.isolateModules(() => {
      keyAfterReload = require('../services/idempotencyKey').getIdempotencyKey(order);
    });

    expect(keyAfterReload).toBe(key);
  });

  test('creates a new key when the order changes', () => {
    const key = getIdempotencyKey(order);

    expect(getIdempotencyKey({ ...order, items: [{ product_id: 1, qty: 2 }] })).not.toBe(key);
  });

  test('creates a new key for the next order after the previous one is placed', () => {
    const key = getIdempotencyKey(order);
    clearIdempotencyKey();

    expect(getIdempotencyKey(order)).not.toBe(key);
  });
});
