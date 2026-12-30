const STORAGE_KEY = 'checkout-idempotency';

const createKey = () => Array.from(
  crypto.getRandomValues(new Uint8Array(16)),
  (byte) => byte.toString(16).padStart(2, '0')
).join('');

/**
 * Key that identifies one attempt to place an order.
 *
 * Sending the same order again (lost connection, double click, page reload) reuses the key, so
 * the server answers with the order it has already created. A changed order gets a new key,
 * because the server refuses a known key that comes with different content.
 */
export const getIdempotencyKey = (orderData) => {
  const content = JSON.stringify(orderData);
  const saved = JSON.parse(sessionStorage.getItem(STORAGE_KEY));
  if (saved?.content === content) {
    return saved.key;
  }

  const key = createKey();
  sessionStorage.setItem(STORAGE_KEY, JSON.stringify({ key, content }));
  return key;
};

/** Call once the order is placed, so that buying the same items again creates a new order. */
export const clearIdempotencyKey = () => sessionStorage.removeItem(STORAGE_KEY);
