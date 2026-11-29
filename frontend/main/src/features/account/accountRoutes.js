import SettingsPage from './SettingsPage';
import SettingsHubPage from './SettingsHubPage';

export function accountRoutes(ProfilePage) {
  return [
    {
      path: 'profile',
      labelKey: 'account:profile.title',
      Component: ProfilePage,
    },
    {
      path: 'settings/password',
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
