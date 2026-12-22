import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useAuth } from '../../context/AuthContext';
import { getProfilePhoto, PROFILE_PHOTO_CHANGED } from '../../features/account/accountApi';
import styles from './AppShell.module.css';

export default function HeaderProfilePhoto() {
  const { t } = useTranslation('account');
  const { token } = useAuth();
  const [photoUrl, setPhotoUrl] = useState(null);
  const [revision, setRevision] = useState(0);

  useEffect(() => {
    const refresh = () => setRevision((value) => value + 1);
    window.addEventListener(PROFILE_PHOTO_CHANGED, refresh);
    return () => window.removeEventListener(PROFILE_PHOTO_CHANGED, refresh);
  }, []);

  useEffect(() => {
    setPhotoUrl(null);
    if (!token) return;

    const request = new AbortController();
    let url;
    getProfilePhoto(token, request.signal, 'thumbnail').then((photo) => {
      if (!photo || request.signal.aborted) return;
      url = URL.createObjectURL(photo);
      setPhotoUrl(url);
    }).catch(() => {
      if (!request.signal.aborted) setPhotoUrl(null);
    });

    return () => {
      request.abort();
      if (url) URL.revokeObjectURL(url);
    };
  }, [token, revision]);

  return photoUrl && (
    <span className={styles.profilePhoto}>
      <img src={photoUrl} alt={t('photo.alt')} />
    </span>
  );
}
