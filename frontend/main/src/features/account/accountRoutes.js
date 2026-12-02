import SettingsPage from './SettingsPage';
import SettingsHubPage from './SettingsHubPage';
import { PASSWORD_SETTINGS_PATH } from '../auth/auth.utils';

export function accountRoutes(ProfilePage) {
  return [
    {
      path: 'profile',
      labelKey: 'account:profile.title',
      Component: ProfilePage,
    },
    {
      path: PASSWORD_SETTINGS_PATH,
      labelKey: 'account:settings.changePassword',
      Component: SettingsPage,
    },
    {
      path: 'settings',
      labelKey: 'account:settings.title',
      Component: SettingsHubPage,
    },
  ];
}
