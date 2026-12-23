import api from '../../Api/axios';

export async function getAccountProfile(endpoint, config) {
  const { data } = await api.get(endpoint, config);
  return data?.data === undefined ? data : data.data;
}

export async function saveSupervisorJobTitle(title) {
  const { data } = await api.patch('supervisor/profile', { job_title: title });
  return data.data.job_title;
}

export async function changePassword(body, token) {
  const response = await api.post('auth/changePassword', body, {
    headers: { Authorization: `Bearer ${token}` },
  });
  return response.data;
}

export const PROFILE_PHOTO_CHANGED = 'syriatel:profile-photo-changed';

const profilePhotoPath = 'profile/photo';

export async function getProfilePhoto(token, signal, variant) {
  const response = await api.get(profilePhotoPath, {
    headers: { Authorization: `Bearer ${token}` },
    responseType: 'blob',
    params: variant ? { variant } : undefined,
    signal,
  });
  return response.status === 204 ? null : response.data;
}

export async function uploadProfilePhoto(file, token) {
  const form = new FormData();
  form.append('image', file);
  const { data } = await api.post(profilePhotoPath, form, {
    headers: { Authorization: `Bearer ${token}` },
    responseType: 'blob',
  });
  window.dispatchEvent(new Event(PROFILE_PHOTO_CHANGED));
  return data;
}

export async function removeProfilePhoto(token) {
  await api.delete(profilePhotoPath, { headers: { Authorization: `Bearer ${token}` } });
  window.dispatchEvent(new Event(PROFILE_PHOTO_CHANGED));
}
