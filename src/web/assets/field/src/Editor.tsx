import { useCallback, useEffect, useRef, useState } from "react";
import AnnotationMedia from "./AnnotationMedia";
import Chip from "./Chip";
import { useAssetModal } from "./selectorModal";
import { t } from "./t";
import {
  type Annotation,
  type AssetPreview,
  type FieldProps,
  INFO_POSITIONS,
  type InfoPosition,
  type Rect,
  type StoryValue,
} from "./types";
import Viewer from "./Viewer";

const mediaSummary = (ann: Annotation) =>
  [
    ann.imageIds.length > 0 &&
      t("{count, plural, =1{# image} other{# images}}", {
        count: ann.imageIds.length,
      }),
    ann.audioIds.length > 0 &&
      t("{count, plural, =1{# audio file} other{# audio files}}", {
        count: ann.audioIds.length,
      }),
    ann.youtubeId && t("YouTube video"),
  ]
    .filter(Boolean)
    .join(", ");

/** Keeps annotations on an image of the given size, e.g. after the image is replaced. */
const clampAnnotations = (
  annotations: Annotation[],
  width: number,
  height: number,
) =>
  annotations.map((a) => {
    if (a.width === 0) {
      return {
        ...a,
        x: Math.min(Math.max(a.x, 0), width),
        y: Math.min(Math.max(a.y, 0), height),
      };
    }
    const w = Math.min(Math.max(a.width, 1), width);
    const h = Math.min(Math.max(a.height, 1), height);
    return {
      ...a,
      width: w,
      height: h,
      x: Math.min(Math.max(a.x, 0), width - w),
      y: Math.min(Math.max(a.y, 0), height - h),
    };
  });

/** Reads the size and Image API version an external IIIF image service declares. */
async function readInfoJson(url: string) {
  const info = await (await fetch(url)).json();
  const context = JSON.stringify(info["@context"] ?? "");
  const profile = Array.isArray(info.profile) ? info.profile[0] : info.profile;
  if (!(info.width > 0 && info.height > 0)) throw new Error("No size");
  return {
    width: Number(info.width),
    height: Number(info.height),
    serviceType: context.includes("image/2")
      ? ("ImageService2" as const)
      : ("ImageService3" as const),
    serviceProfile: typeof profile === "string" ? profile : null,
  };
}

export default function Editor({
  inputId,
  readOnly,
  sources,
  value: initial,
  manifestUrl,
  asset: initialAsset,
  mediaAssets: initialMedia,
}: FieldProps) {
  // An asset's size is known up front; filling it in here, rather than once the
  // image loads, keeps merely opening an entry from creating a draft.
  const [story, setStory] = useState<StoryValue>(() =>
    initialAsset && initial.width === null
      ? { ...initial, width: initialAsset.width, height: initialAsset.height }
      : initial,
  );
  const [asset, setAsset] = useState<AssetPreview | null>(initialAsset);
  const [media, setMedia] = useState(initialMedia);
  const [selectedId, setSelectedId] = useState<string | null>(null);
  const [placing, setPlacing] = useState(false);
  const [urlDraft, setUrlDraft] = useState("");
  const [imageError, setImageError] = useState<string | null>(null);
  const firstRender = useRef(true);
  const textRefs = useRef(new Map<string, HTMLTextAreaElement>());
  const focusTextFor = useRef<string | null>(null);

  // Craft's element editor watches the form for changes, so keep the hidden
  // input in step and let it know.
  useEffect(() => {
    if (firstRender.current) {
      firstRender.current = false;
      return;
    }
    const input = document.getElementById(inputId) as HTMLInputElement | null;
    if (!input) return;
    input.value = JSON.stringify(story);
    input.dispatchEvent(new Event("change", { bubbles: true }));
  }, [story, inputId]);

  useEffect(() => {
    const id = focusTextFor.current;
    if (id) {
      focusTextFor.current = null;
      textRefs.current.get(id)?.focus();
    }
  });

  const update = (patch: Partial<StoryValue>) =>
    setStory((s) => ({ ...s, ...patch }));

  const updateAnnotation = useCallback(
    (id: string, patch: Partial<Annotation>) =>
      setStory((s) => ({
        ...s,
        annotations: s.annotations.map((a) =>
          a.id === id ? { ...a, ...patch } : a,
        ),
      })),
    [],
  );

  const onUpdate = useCallback(
    (id: string, rect: Rect) => updateAnnotation(id, rect),
    [updateAnnotation],
  );

  const onPlace = useCallback((rect: Rect) => {
    const id = crypto.randomUUID();
    setStory((s) => ({
      ...s,
      annotations: [
        ...s.annotations,
        {
          id,
          text: "",
          imageIds: [],
          audioIds: [],
          youtubeId: null,
          x: Math.round(rect.x),
          y: Math.round(rect.y),
          width: Math.round(rect.width),
          height: Math.round(rect.height),
        },
      ],
    }));
    setPlacing(false);
    setSelectedId(id);
    focusTextFor.current = id;
  }, []);

  const onCancelPlace = useCallback(() => setPlacing(false), []);

  const onImageSize = useCallback((width: number, height: number) => {
    setImageError(null);
    setStory((s) =>
      s.width === width && s.height === height
        ? s
        : {
            ...s,
            width,
            height,
            annotations: clampAnnotations(s.annotations, width, height),
          },
    );
  }, []);

  const onImageError = useCallback(
    () =>
      setImageError(
        t(
          "The image couldn’t be loaded. Check it still exists, and that an external IIIF server allows requests from this site.",
        ),
      ),
    [],
  );

  const chooseAsset = useAssetModal(
    "image",
    false,
    sources,
    async ([element]) => {
      if (!element) return;
      try {
        const { data } = await Craft.sendActionRequest<AssetPreview>(
          "POST",
          "storiiies/editor/asset",
          { data: { assetId: element.id } },
        );
        setAsset(data);
        setImageError(null);
        setStory((s) => ({
          ...s,
          assetId: data.id,
          infoJsonUrl: null,
          width: data.width,
          height: data.height,
          serviceType: null,
          serviceProfile: null,
          annotations: clampAnnotations(s.annotations, data.width, data.height),
        }));
      } catch (e) {
        const message = (e as { response?: { data?: { message?: string } } })
          .response?.data?.message;
        Craft.cp.displayError(message ?? t("That image can’t be used."));
      }
    },
  );

  const applyUrl = async () => {
    const draft = urlDraft.trim();
    if (!draft) return;
    const url = draft.endsWith("info.json")
      ? draft
      : `${draft.replace(/\/$/, "")}/info.json`;
    try {
      const info = await readInfoJson(url);
      setAsset(null);
      setImageError(null);
      update({ assetId: null, infoJsonUrl: url, ...info });
    } catch {
      Craft.cp.displayError(
        t(
          "That URL didn’t return a IIIF info.json this site can read. Check the URL, and that the server allows requests from this site.",
        ),
      );
    }
  };

  const removeImage = () => {
    if (
      story.annotations.length > 0 &&
      !window.confirm(
        t("Remove the image? Its annotations will be deleted too."),
      )
    ) {
      return;
    }
    setAsset(null);
    setSelectedId(null);
    setImageError(null);
    update({
      assetId: null,
      infoJsonUrl: null,
      width: null,
      height: null,
      serviceType: null,
      serviceProfile: null,
      annotations: [],
    });
  };

  const move = (index: number, by: number) =>
    setStory((s) => {
      const annotations = [...s.annotations];
      const [item] = annotations.splice(index, 1);
      annotations.splice(index + by, 0, item);
      return { ...s, annotations };
    });

  const remove = (id: string) => {
    setStory((s) => ({
      ...s,
      annotations: s.annotations.filter((a) => a.id !== id),
    }));
    if (selectedId === id) setSelectedId(null);
  };

  // Assets are shown from a browser-friendly copy declared at the asset's
  // real size, so annotation coordinates stay in the original's pixels.
  const tileSource =
    asset?.url != null
      ? {
          type: "legacy-image-pyramid",
          levels: [
            { url: asset.url, width: asset.width, height: asset.height },
          ],
        }
      : story.infoJsonUrl;
  const sourceKey = asset ? `asset:${asset.url}` : (story.infoJsonUrl ?? "");
  const missingAsset = story.assetId !== null && asset === null;

  if (!story.assetId && !story.infoJsonUrl) {
    if (readOnly) {
      return <p className="light">{t("No image.")}</p>;
    }
    return (
      <div className="storiiies-empty">
        <button
          type="button"
          className="btn dashed add icon"
          onClick={chooseAsset}
        >
          {t("Choose an image")}
        </button>
        <p className="light">{t("or use an image from a IIIF server")}</p>
        <div className="flex flex-nowrap">
          <input
            type="url"
            className="text fullwidth"
            placeholder="https://example.org/iiif/image/info.json"
            aria-label={t("IIIF image info.json URL")}
            value={urlDraft}
            onChange={(e) => setUrlDraft(e.target.value)}
            onKeyDown={(e) => {
              if (e.key === "Enter") {
                e.preventDefault();
                applyUrl();
              }
            }}
          />
          <button type="button" className="btn" onClick={applyUrl}>
            {t("Use")}
          </button>
        </div>
      </div>
    );
  }

  const isPin = story.mode === "pin";
  const addLabel = isPin ? t("Add pin") : t("Add region");

  return (
    <div className="storiiies-editor">
      <div className="storiiies-toolbar">
        <ul className="elements chips chips-small storiiies-image">
          <li>
            <Chip
              label={
                asset
                  ? asset.title
                  : (story.infoJsonUrl ??
                    t("Missing asset {id}", { id: story.assetId ?? "" }))
              }
              thumbUrl={asset?.thumbUrl}
            />
          </li>
        </ul>
        {!readOnly && (
          <div className="flex">
            {story.assetId !== null && (
              <button type="button" className="btn small" onClick={chooseAsset}>
                {t("Replace")}
              </button>
            )}
            <button type="button" className="btn small" onClick={removeImage}>
              {t("Remove image")}
            </button>
          </div>
        )}
      </div>

      {!readOnly && (
        <div className="storiiies-toolbar">
          <fieldset
            className="radio-group storiiies-mode"
            disabled={story.annotations.length > 0}
          >
            <legend className="visually-hidden">{t("Annotation type")}</legend>
            {(["region", "pin"] as const).map((mode) => (
              <div key={mode}>
                <input
                  type="radio"
                  className="radio"
                  name={`${inputId}-mode`}
                  // A form that doesn't exist, so the radios group but aren't posted with the entry.
                  form={`${inputId}-mode-form`}
                  id={`${inputId}-mode-${mode}`}
                  checked={story.mode === mode}
                  onChange={() => update({ mode })}
                />
                <label htmlFor={`${inputId}-mode-${mode}`}>
                  {mode === "region" ? t("Regions") : t("Pins")}
                </label>
              </div>
            ))}
          </fieldset>
          {story.annotations.length > 0 && (
            <span className="light smalltext storiiies-mode-hint">
              {t("Delete all annotations to change the type")}
            </span>
          )}
          <button
            type="button"
            className={`btn add icon ${placing ? "active" : "submit"}`}
            aria-pressed={placing}
            disabled={imageError !== null || missingAsset}
            onClick={() => setPlacing((p) => !p)}
          >
            {placing ? t("Cancel") : addLabel}
          </button>
        </div>
      )}

      {missingAsset || imageError ? (
        <div className="storiiies-viewer-wrap storiiies-image-error">
          <p className="error">
            {missingAsset ? t("The image asset no longer exists.") : imageError}{" "}
            {!readOnly && t("Remove the image or choose another.")}
          </p>
        </div>
      ) : (
        tileSource && (
          <Viewer
            tileSource={tileSource}
            sourceKey={sourceKey}
            readOnly={readOnly}
            annotations={story.annotations}
            mode={story.mode}
            selectedId={selectedId}
            placing={placing}
            onSelect={setSelectedId}
            onUpdate={onUpdate}
            onPlace={onPlace}
            onCancelPlace={onCancelPlace}
            onImageSize={onImageSize}
            onError={onImageError}
          />
        )
      )}

      {story.annotations.length === 0 ? (
        !readOnly && (
          <p className="light">
            {t("No annotations yet. Use “{label}” and click on the image.", {
              label: addLabel,
            })}
          </p>
        )
      ) : (
        <ol className="storiiies-list">
          {story.annotations.map((ann, index) => (
            <li
              key={ann.id}
              className={ann.id === selectedId ? "is-selected" : undefined}
            >
              <button
                type="button"
                className="storiiies-number"
                aria-label={t("Show annotation {number}", {
                  number: index + 1,
                })}
                onClick={() => setSelectedId(ann.id)}
              >
                {index + 1}
              </button>
              <div className="storiiies-body">
                <textarea
                  ref={(el) => {
                    if (el) textRefs.current.set(ann.id, el);
                    else textRefs.current.delete(ann.id);
                  }}
                  className="text fullwidth"
                  rows={ann.id === selectedId ? 4 : 2}
                  placeholder={t("Annotation text")}
                  aria-label={t("Annotation {number} text", {
                    number: index + 1,
                  })}
                  readOnly={readOnly}
                  value={ann.text}
                  onFocus={() => setSelectedId(ann.id)}
                  onChange={(e) =>
                    updateAnnotation(ann.id, { text: e.target.value })
                  }
                />
                {ann.id === selectedId ? (
                  <AnnotationMedia
                    annotation={ann}
                    sources={sources}
                    media={media}
                    readOnly={readOnly}
                    onChange={(patch) => updateAnnotation(ann.id, patch)}
                    onAssetsChosen={(chosen) =>
                      setMedia((m) => ({
                        ...m,
                        ...Object.fromEntries(chosen.map((a) => [a.id, a])),
                      }))
                    }
                  />
                ) : (
                  mediaSummary(ann) && (
                    <p className="light storiiies-media-summary">
                      {mediaSummary(ann)}
                    </p>
                  )
                )}
              </div>
              {!readOnly && (
                <div className="storiiies-actions">
                  <button
                    type="button"
                    className="btn small"
                    title={t("Move up")}
                    aria-label={t("Move annotation {number} up", {
                      number: index + 1,
                    })}
                    disabled={index === 0}
                    onClick={() => move(index, -1)}
                  >
                    ↑
                  </button>
                  <button
                    type="button"
                    className="btn small"
                    title={t("Move down")}
                    aria-label={t("Move annotation {number} down", {
                      number: index + 1,
                    })}
                    disabled={index === story.annotations.length - 1}
                    onClick={() => move(index, 1)}
                  >
                    ↓
                  </button>
                  <button
                    type="button"
                    className="delete icon"
                    title={t("Delete")}
                    aria-label={t("Delete annotation {number}", {
                      number: index + 1,
                    })}
                    onClick={() => remove(ann.id)}
                  />
                </div>
              )}
            </li>
          ))}
        </ol>
      )}

      <details className="storiiies-settings">
        <summary>{t("Story settings")}</summary>
        <fieldset className="storiiies-settings-fields" disabled={readOnly}>
          <div className="field">
            <div className="heading">
              <label htmlFor={`${inputId}-summary`}>{t("Summary")}</label>
            </div>
            <div className="instructions">
              <p>{t("Shown on the title slide, under the entry title.")}</p>
            </div>
            <div className="input">
              <textarea
                id={`${inputId}-summary`}
                className="text fullwidth nicetext"
                rows={3}
                value={story.summary}
                onChange={(e) => update({ summary: e.target.value })}
              />
            </div>
          </div>
          <div className="field">
            <div className="heading">
              <label htmlFor={`${inputId}-info-position`}>
                {t("Text panel position")}
              </label>
            </div>
            <div className="instructions">
              <p>
                {t(
                  "Which corner of the viewer the text sits in on wide screens.",
                )}
              </p>
            </div>
            <div className="input">
              <div className="select">
                <select
                  id={`${inputId}-info-position`}
                  value={story.infoPosition}
                  onChange={(e) =>
                    update({ infoPosition: e.target.value as InfoPosition })
                  }
                >
                  {INFO_POSITIONS.map((p) => (
                    <option key={p} value={p}>
                      {t(p.replace("-", " "))}
                    </option>
                  ))}
                </select>
              </div>
            </div>
          </div>
          {!isPin && (
            <div className="field lightswitch-field">
              <div className="heading">
                <label htmlFor={`${inputId}-markers`}>
                  {t("Region markers")}
                </label>
              </div>
              <div className="instructions">
                <p>
                  {t("Show a clickable marker on the centre of each region.")}
                </p>
              </div>
              <div className="input">
                <button
                  type="button"
                  id={`${inputId}-markers`}
                  className={`lightswitch${story.regionMarkers ? " on" : ""}`}
                  role="switch"
                  aria-checked={story.regionMarkers}
                  disabled={readOnly}
                  onClick={() =>
                    update({ regionMarkers: !story.regionMarkers })
                  }
                >
                  <div className="lightswitch-container">
                    <div className="handle" />
                  </div>
                </button>
              </div>
            </div>
          )}
        </fieldset>
      </details>

      {manifestUrl && (
        <p className="light">
          {t("Manifest (saved version):")}{" "}
          <a href={manifestUrl} target="_blank" rel="noopener">
            {manifestUrl}
          </a>
        </p>
      )}
    </div>
  );
}
