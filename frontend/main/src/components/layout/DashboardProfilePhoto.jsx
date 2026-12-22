import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useAuth } from '../../context/AuthContext';
import { getProfilePhoto } from '../../features/account/accountApi';
import styles from './AppShell.module.css';

export default function DashboardProfilePhoto() {
  const { t } = useTranslation('account');
  const { token } = useAuth();
  const [photoUrl, setPhotoUrl] = useState(null);

  useEffect(() => {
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
  }, [token]);

  return photoUrl && (
    <span className={styles.profilePhoto}>
      <img src={photoUrl} alt={t('photo.alt')} />
    </span>
  );
}
