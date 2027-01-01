import { renderHook, waitFor } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import apiService from '../../../api/apiService';
import { useMenu } from '../hooks/useMenu';

jest.mock('../../../api/apiService', () => ({ __esModule: true, default: { get: jest.fn() } }));
jest.mock('../../../store/useSettingsStore', () => ({ __esModule: true, default: (select) => select({ language: 'vi' }) }));

const renderMenus = () => {
  const client = new QueryClient();
  return renderHook(() => [useMenu('main-menu'), useMenu('footer-menu')], {
    wrapper: ({ children }) => <QueryClientProvider client={client}>{children}</QueryClientProvider>,
  });
};

describe('useMenu', () => {
  beforeEach(() => jest.clearAllMocks());

  test('header and footer share one request and get their own menu', async () => {
    apiService.get.mockResolvedValue({
      success: true,
      data: [
        { slug: 'footer-menu', menu_items: [{ id: 2 }] },
        { slug: 'main-menu', menu_items: [{ id: 1 }] },
      ],
    });
    const { result } = renderMenus();

    await waitFor(() => expect(result.current[0].menuItems).toEqual([{ id: 1 }]));
    expect(result.current[1].menuItems).toEqual([{ id: 2 }]);
    expect(apiService.get.mock.calls).toEqual([['menus']]);
  });

  test('a shop without menus gives an empty menu', async () => {
    apiService.get.mockResolvedValue({ success: true, data: [] });
    const { result } = renderMenus();

    await waitFor(() => expect(result.current[0].isLoading).toBe(false));
    expect(result.current[0].menuItems).toEqual([]);
    expect(result.current[0].error).toBeNull();
  });
});
