import { createContext, useContext, useEffect, useState } from "react";
import { Alert, toast } from "@tracht-digital-labs/tds-shared/components";
import { apiFetch } from "@tracht-digital-labs/tds-shared/api";

/**
 * Which site an image field uploads to. The structured form is generic over
 * sections, so the site arrives by context rather than through every field.
 */
export const MediaSiteContext = createContext<string | null>(null);

const MEDIA_KEY = /^[a-f0-9]{24}$/;
const ACCEPT = "image/png,image/jpeg,image/webp,image/svg+xml";

/** The image behind a key, loaded through the API so the panel's auth applies. */
function usePreview(siteKey: string | null, mediaKey: string): string | null {
  const [url, setUrl] = useState<string | null>(null);
  useEffect(() => {
    if (siteKey === null || !MEDIA_KEY.test(mediaKey)) {
      setUrl(null);
      return;
    }
    let objectUrl: string | null = null;
    let live = true;
    apiFetch(`/cms/sites/${siteKey}/media/${mediaKey}/file`)
      .then((res) => (res.ok ? res.blob() : null))
      .then((blob) => {
        if (!live || blob === null) return;
        objectUrl = URL.createObjectURL(blob);
        setUrl(objectUrl);
      })
      .catch(() => setUrl(null));
    return () => {
      live = false;
      if (objectUrl !== null) URL.revokeObjectURL(objectUrl);
    };
  }, [siteKey, mediaKey]);
  return url;
}

/**
 * An image a block points at: upload a PNG, JPEG, WebP or SVG, see it, and
 * store its media key. The key is the field's whole value, so a block's JSON
 * stays plain strings and the public site decides how to serve the bytes.
 */
export function ImageField({ value, onChange }: { value: unknown; onChange: (v: string) => void }) {
  const siteKey = useContext(MediaSiteContext);
  const mediaKey = typeof value === "string" ? value : "";
  const preview = usePreview(siteKey, mediaKey);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const upload = async (file: File) => {
    if (siteKey === null) return;
    setError(null);
    setBusy(true);
    const body = new FormData();
    // No Content-Type header: the browser sets the multipart boundary.
    body.append("file", file);
    let res: Response;
    try {
      res = await apiFetch(`/cms/sites/${siteKey}/media`, { method: "POST", body });
    } catch {
      setBusy(false);
      toast.danger("Upload fehlgeschlagen (Netzwerkfehler).");
      return;
    }
    setBusy(false);
    if (res.ok) {
      const result = (await res.json().catch(() => ({}))) as { media?: { key?: string } };
      const key = result.media?.key ?? "";
      if (MEDIA_KEY.test(key)) {
        onChange(key);
        return;
      }
    }
    if (res.status === 415) setError("Nur PNG, JPEG, WebP oder SVG ohne Skripte.");
    else if (res.status === 413) setError("Die Datei ist größer als 1 MB.");
    else toast.danger(`Upload fehlgeschlagen (HTTP ${res.status}).`);
  };

  return (
    <div className="cms-form__image tds-stack tds-stack--tight">
      {preview !== null ? (
        <img src={preview} alt="Vorschau des hochgeladenen Bildes" className="h-16 w-auto max-w-48 object-contain" />
      ) : mediaKey !== "" ? (
        <p className="text-xs opacity-60">Bild {mediaKey} wird geladen oder fehlt.</p>
      ) : (
        <p className="text-xs opacity-60">Noch kein Bild.</p>
      )}
      <input
        type="file"
        accept={ACCEPT}
        disabled={busy || siteKey === null}
        onChange={(e) => {
          const file = e.target.files?.[0];
          e.target.value = "";
          if (file) void upload(file);
        }}
      />
      {error !== null ? <Alert>{error}</Alert> : null}
    </div>
  );
}
