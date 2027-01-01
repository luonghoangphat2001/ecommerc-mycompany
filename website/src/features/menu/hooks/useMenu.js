import { useQuery } from '@tanstack/react-query';
import menuApi from '../services/menuApi';
import { unwrapApiList } from '../../../api/apiResponse';
import useSettingsStore from '../../../store/useSettingsStore';

/**
 * Hook to get one menu. It reads the menu list, because a shop without that menu is normal:
 * callers then use their default links, and asking for the menu itself would answer 404.
 * All menus on a page share the same request.
 */
export const useMenu = (slug = 'main-menu') => {
  const { menus, isLoading, error } = useAllMenus();
  const menu = menus.find((item) => item.slug === slug);

  return {
    menu,
    menuItems: menu?.menu_items || [],
    isLoading,
    error,
  };
};

/**
 * Hook to fetch all menus
 */
export const useAllMenus = () => {
  const language = useSettingsStore((state) => state.language);
  const { data, isLoading, error } = useQuery({
    queryKey: ['menus', language],
    queryFn: async () => {
      try {
        const response = await menuApi.getAllMenus();
        return unwrapApiList(response, []);
      } catch (error) {
        // Silently fallback
        return [];
      }
    },
    staleTime: 1000 * 60 * 30,
    retry: false,
  });

  return {
    menus: data || [],
    isLoading,
    error,
  };
};

export default useMenu;
