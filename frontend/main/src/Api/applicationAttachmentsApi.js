import api from "./axios";
import { downloadEncodedFile } from "./downloadEncodedFile";

export async function downloadApplicationAttachment(applicationId, type, path = `application/${applicationId}/attachments/${type}`) {
  const { data } = await api.get(path, {
    params: { format: "json" },
  });
  downloadEncodedFile(data, type, data?.filename);
}
