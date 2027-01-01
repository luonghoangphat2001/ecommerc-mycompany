import { act, renderHook } from '@testing-library/react';
import useCartStore from '../../cart/store/useCartStore';
import useProductDetail from '../hooks/useProductDetail';

jest.mock('@tanstack/react-query', () => ({ useQuery: () => ({ data: undefined }) }));
jest.mock('react-hot-toast', () => ({ __esModule: true, default: { error: jest.fn(), success: jest.fn() } }));
jest.mock('../services/productApi', () => ({ __esModule: true, default: {} }));
jest.mock('../../../api/apiService', () => ({
  __esModule: true,
  default: { post: () => Promise.resolve({ data: {} }) },
}));

const shirt = {
  id: 52,
  name: 'Shirt',
  product_type: 'variable',
  price: 450000,
  effective_price: 450000,
  attributes: [{ name: 'size', options: ['M', 'L'] }],
  variants: [
    { id: 2, attributes: { size: 'M' }, price: 390000, effective_price: 390000, stock: 5 },
    { id: 3, attributes: { size: 'L' }, price: 420000, effective_price: 410000, stock: 5 },
  ],
};

describe('useProductDetail', () => {
  test('puts the chosen variant in the cart with the price of that variant', async () => {
    const { result } = renderHook(() => useProductDetail(shirt));

    await act(async () => result.current.handleAttributeChange('size', 'L'));
    await act(async () => result.current.handleAddToCart());

    expect(useCartStore.getState().items).toEqual([
      expect.objectContaining({ id: 52, variant_id: 3, price: 410000, effective_price: 410000, quantity: 1 }),
    ]);
  });
});
