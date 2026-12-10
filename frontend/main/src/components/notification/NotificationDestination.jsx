import { useEffect, useState } from "react";
import { Navigate, useParams } from "react-router-dom";
import api from "../../Api/axios";
import Loading from "../ui/Loading";

export default function NotificationDestination({ basePath }) {
  const { id } = useParams();
  const [result, setResult] = useState(null);
  const fallback = `${basePath}/notification`;

  useEffect(() => {
    if (!/^[1-9]\d*$/.test(id)) return;
    const controller = new AbortController();
    api.get(`notification/${id}/destination`, { signal: controller.signal }).then(({ data }) => {
      const path = data.data?.path;
      const valid = typeof path === "string" && path.startsWith(`${basePath}/`)
        && !path.includes("\\") && !path.startsWith(`${fallback}/`);
      if (!controller.signal.aborted) setResult({ id, path: valid ? path : fallback });
    }).catch(() => {
      if (!controller.signal.aborted) setResult({ id, path: fallback });
    });
    return () => controller.abort();
  }, [basePath, fallback, id]);

  if (!/^[1-9]\d*$/.test(id)) return <Navigate replace to={fallback} />;
  return result?.id === id ? <Navigate replace to={result.path} /> : <Loading />;
}
