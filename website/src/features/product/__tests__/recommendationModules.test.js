import { renderHook } from '@testing-library/react';
import { useQuery } from '@tanstack/react-query';
import useSettingsStore from '../../../store/useSettingsStore';
import useProductDetail from '../hooks/useProductDetail';

jest.mock('@tanstack/react-query', () => ({ useQuery: jest.fn() }));
jest.mock('../services/productApi', () => ({ __esModule: true, default: {} }));
jest.mock('../../../api/apiService', () => ({ __esModule: true, default: {} }));

const requested = (settings) => {
  useQuery.mockReset().mockReturnValue({ data: undefined });
  useSettingsStore.setState({ settings });
  renderHook(() => useProductDetail({ id: 31, product_type: 'simple' }));
  return useQuery.mock.calls.map(([query]) => query).filter(({ enabled }) => enabled).map(({ queryKey }) => queryKey[0]);
};

describe('upsell and cross-sell requests', () => {
  test('are sent only for the modules that are on', () => {
    expect(requested({ marketing: { upsell_enabled: true, cross_sell_enabled: true } }))
      .toEqual(expect.arrayContaining(['product-upsells', 'product-cross-sells']));

    const onlyUpsell = requested({ marketing: { upsell_enabled: true, cross_sell_enabled: false } });
    expect(onlyUpsell).toContain('product-upsells');
    expect(onlyUpsell).not.toContain('product-cross-sells');
  });

  test('wait for the settings', () => {
    const names = requested(null);
    expect(names).not.toContain('product-upsells');
    expect(names).not.toContain('product-cross-sells');
  });
});
