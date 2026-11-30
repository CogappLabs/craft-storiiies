import { useCallback, useEffect, useRef, useState } from "react";
import AnnotationMedia from "./AnnotationMedia";
import Chip from "./Chip";
import {
  type Annotation,
  type AssetSummary,
  type FieldProps,
  INFO_POSITIONS,
  type InfoPosition,
  type Rect,
  type StoryValue,
} from "./types";
import Viewer from "./Viewer";

const plural = (n: number, word: string) => `${n} ${word}${n === 1 ? "" : "s"}`;

const mediaSummary = (ann: Annotation) =>
  [
    ann.imageIds.length > 0 && plural(ann.imageIds.length, "image"),
    ann.audioIds.length > 0 && plural(ann.audioIds.length, "audio file"),
    ann.youtubeId && "YouTube video",
  ]
    .filter(Boolean)
    .join(", ");

export default function Editor({
  inputId,
  value: initial,
  assetInfoJsonUrl,
  manifestUrl,
  asset: initialAsset,
  mediaAssets: initialMedia,
}: FieldProps) {
  const [story, setStory] = useState<StoryValue>(initial);
  const [asset, setAsset] = useState<AssetSummary | null>(initialAsset);
  const [media, setMedia] = useState(initialMedia);
  const [selectedId, setSelectedId] = useState<string | null>(null);
  const [placing, setPlacing] = useState(false);
  const [urlDraft, setUrlDraft] = useState("");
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
    const round = (n: number) => Math.round(n);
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
          x: round(rect.x),
          y: round(rect.y),
          width: round(rect.width),
          height: round(rect.height),
        },
      ],
    }));
    setPlacing(false);
    setSelectedId(id);
    focusTextFor.current = id;
  }, []);

  const onCancelPlace = useCallback(() => setPlacing(false), []);

  const onImageSize = useCallback(
    (width: number, height: number) =>
      setStory((s) =>
        s.width === width && s.height === height ? s : { ...s, width, height },
      ),
    [],
  );

  const chooseAsset = () =>
    Craft.createElementSelectorModal("craft\\elements\\Asset", {
      multiSelect: false,
      criteria: { kind: ["image"] },
      onSelect: ([element]) => {
        if (!element) return;
        const img = element.$element[0]?.querySelector("img");
        setAsset({
          id: element.id,
          title: element.label,
          thumbUrl: img?.currentSrc || img?.src || null,
        });
        update({ assetId: element.id, infoJsonUrl: null });
      },
    });

  const applyUrl = () => {
    const url = urlDraft.trim();
    if (!url) return;
    setAsset(null);
    update({
      assetId: null,
      infoJsonUrl: url.endsWith("info.json")
        ? url
        : `${url.replace(/\/$/, "")}/info.json`,
    });
  };

  const removeImage = () => {
    if (
      story.annotations.length > 0 &&
      !window.confirm("Remove the image? Its annotations will be deleted too.")
    ) {
      return;
    }
    setAsset(null);
    setSelectedId(null);
    update({
      assetId: null,
      infoJsonUrl: null,
      width: null,
      height: null,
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

  const tileSource =
    story.assetId !== null
      ? assetInfoJsonUrl.replace("__ID__", String(story.assetId))
      : story.infoJsonUrl;

  if (!tileSource) {
    return (
      <div className="storiiies-empty">
        <button
          type="button"
          className="btn dashed add icon"
          onClick={chooseAsset}
        >
          Choose an image
        </button>
        <p className="light">or use an image from a IIIF server</p>
        <div className="flex flex-nowrap">
          <input
            type="url"
            className="text fullwidth"
            placeholder="https://example.org/iiif/image/info.json"
            aria-label="IIIF image info.json URL"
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
            Use
          </button>
        </div>
      </div>
    );
  }

  const isPin = story.mode === "pin";

  return (
    <div className="storiiies-editor">
      <div className="storiiies-toolbar">
        <ul className="elements chips chips-small storiiies-image">
          <li>
            <Chip
              label={asset ? asset.title : story.infoJsonUrl}
              thumbUrl={asset?.thumbUrl}
            />
          </li>
        </ul>
        <div className="flex">
          {story.assetId !== null && (
            <button type="button" className="btn small" onClick={chooseAsset}>
              Replace
            </button>
          )}
          <button type="button" className="btn small" onClick={removeImage}>
            Remove image
          </button>
        </div>
      </div>

      <div className="storiiies-toolbar">
        <fieldset
          className="radio-group storiiies-mode"
          disabled={story.annotations.length > 0}
          title={
            story.annotations.length > 0
              ? "Delete all annotations to change the type"
              : undefined
          }
        >
          <legend className="visually-hidden">Annotation type</legend>
          {(["region", "pin"] as const).map((mode) => (
            <div key={mode}>
              <input
                type="radio"
                className="radio"
                id={`${inputId}-mode-${mode}`}
                checked={story.mode === mode}
                onChange={() => update({ mode })}
              />
              <label htmlFor={`${inputId}-mode-${mode}`}>
                {mode === "region" ? "Regions" : "Pins"}
              </label>
            </div>
          ))}
        </fieldset>
        <button
          type="button"
          className={`btn add icon ${placing ? "active" : "submit"}`}
          aria-pressed={placing}
          onClick={() => setPlacing((p) => !p)}
        >
          {placing ? "Cancel" : isPin ? "Add pin" : "Add region"}
        </button>
      </div>

      <Viewer
        tileSource={tileSource}
        annotations={story.annotations}
        mode={story.mode}
        selectedId={selectedId}
        placing={placing}
        onSelect={setSelectedId}
        onUpdate={onUpdate}
        onPlace={onPlace}
        onCancelPlace={onCancelPlace}
        onImageSize={onImageSize}
      />

      {story.annotations.length === 0 ? (
        <p className="light">
          No annotations yet. Use “{isPin ? "Add pin" : "Add region"}” and click
          on the image.
        </p>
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
                aria-label={`Show annotation ${index + 1}`}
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
                  placeholder="Annotation text"
                  aria-label={`Annotation ${index + 1} text`}
                  value={ann.text}
                  onFocus={() => setSelectedId(ann.id)}
                  onChange={(e) =>
                    updateAnnotation(ann.id, { text: e.target.value })
                  }
                />
                {ann.id === selectedId ? (
                  <AnnotationMedia
                    annotation={ann}
                    media={media}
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
              <div className="storiiies-actions">
                <button
                  type="button"
                  className="btn small"
                  title="Move up"
                  aria-label={`Move annotation ${index + 1} up`}
                  disabled={index === 0}
                  onClick={() => move(index, -1)}
                >
                  ↑
                </button>
                <button
                  type="button"
                  className="btn small"
                  title="Move down"
                  aria-label={`Move annotation ${index + 1} down`}
                  disabled={index === story.annotations.length - 1}
                  onClick={() => move(index, 1)}
                >
                  ↓
                </button>
                <button
                  type="button"
                  className="delete icon"
                  title="Delete"
                  aria-label={`Delete annotation ${index + 1}`}
                  onClick={() => remove(ann.id)}
                />
              </div>
            </li>
          ))}
        </ol>
      )}

      <details className="storiiies-settings">
        <summary>Story settings</summary>
        <div className="field">
          <div className="heading">
            <label htmlFor={`${inputId}-summary`}>Summary</label>
          </div>
          <div className="instructions">
            <p>Shown on the title slide, under the entry title.</p>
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
              Text panel position
            </label>
          </div>
          <div className="instructions">
            <p>Which corner of the viewer the text sits in on wide screens.</p>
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
                    {p.replace("-", " ")}
                  </option>
                ))}
              </select>
            </div>
          </div>
        </div>
        {!isPin && (
          <div className="field lightswitch-field">
            <div className="heading">
              <label htmlFor={`${inputId}-markers`}>Region markers</label>
            </div>
            <div className="instructions">
              <p>Show a clickable marker on the centre of each region.</p>
            </div>
            <div className="input">
              <button
                type="button"
                id={`${inputId}-markers`}
                className={`lightswitch${story.regionMarkers ? " on" : ""}`}
                role="switch"
                aria-checked={story.regionMarkers}
                onClick={() => update({ regionMarkers: !story.regionMarkers })}
              >
                <div className="lightswitch-container">
                  <div className="handle" />
                </div>
              </button>
            </div>
          </div>
        )}
      </details>

      {manifestUrl && (
        <p className="light">
          Manifest (saved version):{" "}
          <a href={manifestUrl} target="_blank" rel="noopener">
            {manifestUrl}
          </a>
        </p>
      )}
    </div>
  );
}
