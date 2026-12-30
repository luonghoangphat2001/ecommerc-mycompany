import { webcrypto } from 'crypto';
import { act, renderHook } from '@testing-library/react';
import apiService from '../../../api/apiService';
import useCartStore from '../../cart/store/useCartStore';
import useCheckoutForm from '../hooks/useCheckoutForm';

const mockNavigate = jest.fn();

// The published package has no entry point that Jest 27 can resolve.
jest.mock('react-router-dom', () => ({ useNavigate: () => mockNavigate }), { virtual: true });
jest.mock('react-hot-toast', () => ({ __esModule: true, default: { error: jest.fn() } }));
jest.mock('../../../api/apiService', () => ({ __esModule: true, default: { post: jest.fn() } }));
jest.mock('../../../store/useSettingsStore', () => {
  const state = { translate: (key) => key };
  return { __esModule: true, default: Object.assign((select) => select(state), { getState: () => state }) };
});
jest.mock('../../address/hooks/useUserAddress', () => ({ __esModule: true, default: () => ({}) }));

const shirt = { id: 52, name: 'Shirt', price: 390000, effective_price: 390000, variant_id: 2 };
const mug = { id: 7, name: 'Mug', price: 50000, effective_price: 50000 };

const orderRequests = () => apiService.post.mock.calls
  .filter(([url]) => url === 'orders')
  .map(([, body, config]) => ({ body, key: config.headers['Idempotency-Key'] }));

const answerOrdersWith = (...answers) => {
  apiService.post.mockImplementation((url) => (
    url === 'orders' ? answers.shift()() : Promise.resolve({ data: {} })
  ));
};
const placed = () => Promise.resolve({ success: true, data: { number: 'OR-1' } });
const lostConnection = () => Promise.reject(new Error('Network Error'));
const refused = (status, data) => () => Promise.reject(Object.assign(new Error('refused'), { response: { status, data } }));

const openCheckout = () => renderHook(() => useCheckoutForm(null)).result;
const submit = (form) => act(() => form.current.handleSubmit({ preventDefault: () => {} }));

describe('useCheckoutForm', () => {
  beforeAll(() => {
    // jsdom does not provide the Web Crypto API that browsers have.
    Object.defineProperty(global, 'crypto', { value: webcrypto, configurable: true });
  });

  beforeEach(async () => {
    sessionStorage.clear();
    mockNavigate.mockClear();
    apiService.post.mockReset();
    answerOrdersWith(placed);
    jest.spyOn(console, 'error').mockImplementation(() => {});
    await useCartStore.getState().clearCart();
  });

  afterEach(() => console.error.mockRestore());

  test('sends the chosen variant of each product', async () => {
    await useCartStore.getState().addToCart(shirt, 2);
    await useCartStore.getState().addToCart({ ...shirt, variant_id: 3, price: 410000, effective_price: 410000 }, 1);
    await useCartStore.getState().addToCart(mug, 1);

    await submit(openCheckout());

    expect(orderRequests()[0].body.items).toEqual([
      { product_id: 7, variant_id: null, qty: 1, price: 50000 },
      { product_id: 52, variant_id: 2, qty: 2, price: 390000 },
      { product_id: 52, variant_id: 3, qty: 1, price: 410000 },
    ]);
  });

  test('sends the same key when the buyer tries again after losing the connection', async () => {
    await useCartStore.getState().addToCart(mug, 1);
    answerOrdersWith(lostConnection, placed);
    const form = openCheckout();

    await submit(form);
    expect(form.current.error).toBe('checkout.generic_error');
    expect(useCartStore.getState().items).toHaveLength(1);

    await submit(form);
    const [first, second] = orderRequests();
    expect(first.key).toBeTruthy();
    expect(second.key).toBe(first.key);
    expect(mockNavigate).toHaveBeenCalledWith('/checkout/success', { state: { order: { number: 'OR-1' } } });
    expect(useCartStore.getState().items).toHaveLength(0);
  });

  test('uses a new key when the buyer orders the same items again later', async () => {
    answerOrdersWith(placed, placed);

    await useCartStore.getState().addToCart(mug, 1);
    await submit(openCheckout());
    await useCartStore.getState().addToCart(mug, 1);
    await submit(openCheckout());

    const [first, second] = orderRequests();
    expect(second.body).toEqual(first.body);
    expect(second.key).not.toBe(first.key);
  });

  test('shows the reason why the server refused the order', async () => {
    await useCartStore.getState().addToCart(mug, 1);
    answerOrdersWith(
      refused(422, { message: 'Validation Error', data: { items: ['Not enough stock.'] } }),
      refused(422, { message: 'This coupon has expired.' }),
    );
    const form = openCheckout();

    await submit(form);
    expect(form.current.error).toBe('Not enough stock.');

    await submit(form);
    expect(form.current.error).toBe('This coupon has expired.');
  });
});
