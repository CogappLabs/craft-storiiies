import { useState } from "react";
import Chip from "./Chip";
import type { Annotation, MediaAsset } from "./types";
import { parseYoutubeId } from "./youtube";

type Props = {
  annotation: Annotation;
  media: Record<string, MediaAsset>;
  onChange: (patch: Partial<Annotation>) => void;
  onAssetsChosen: (assets: MediaAsset[]) => void;
};

export default function AnnotationMedia({
  annotation,
  media,
  onChange,
  onAssetsChosen,
}: Props) {
  const [youtubeDraft, setYoutubeDraft] = useState("");
  const [youtubeError, setYoutubeError] = useState(false);

  // The modal's Upload button adds new files as assets too.
  const choose = (kind: "image" | "audio") =>
    Craft.createElementSelectorModal("craft\\elements\\Asset", {
      multiSelect: true,
      criteria: { kind: [kind] },
      onSelect: (elements) => {
        const chosen = elements.map((element) => {
          const img = element.$element[0]?.querySelector("img");
          return {
            id: element.id,
            title: element.label,
            kind,
            thumbUrl: img?.currentSrc || img?.src || null,
          };
        });
        onAssetsChosen(chosen);
        const key = kind === "image" ? "imageIds" : "audioIds";
        const ids = [...annotation[key]];
        for (const { id } of chosen) {
          if (!ids.includes(id)) ids.push(id);
        }
        onChange({ [key]: ids });
      },
    });

  const setYoutube = () => {
    const id = parseYoutubeId(youtubeDraft);
    setYoutubeError(id === null);
    if (id) {
      onChange({ youtubeId: id });
      setYoutubeDraft("");
    }
  };

  const chips = (key: "imageIds" | "audioIds") =>
    annotation[key].length > 0 && (
      <ul className="elements chips chips-small">
        {annotation[key].map((id) => {
          const asset = media[id];
          const title = asset?.title ?? `Asset ${id}`;
          return (
            <li key={id}>
              <Chip
                label={title}
                thumbUrl={asset?.thumbUrl}
                removeLabel={`Remove ${title}`}
                onRemove={() =>
                  onChange({ [key]: annotation[key].filter((x) => x !== id) })
                }
              />
            </li>
          );
        })}
      </ul>
    );

  const addButton = (kind: "image" | "audio", label: string) => (
    <button
      type="button"
      className="btn dashed add icon small"
      onClick={() => choose(kind)}
    >
      {label}
    </button>
  );

  return (
    <div className="storiiies-media">
      <div className="field">
        <div className="heading">
          <span className="storiiies-media-label">Images</span>
        </div>
        <div className="input">
          {chips("imageIds")}
          {addButton("image", "Add an image")}
        </div>
      </div>
      <div className="field">
        <div className="heading">
          <span className="storiiies-media-label">Audio</span>
        </div>
        <div className="input">
          {chips("audioIds")}
          {addButton("audio", "Add audio")}
        </div>
      </div>
      <div className="field">
        <div className="heading">
          <label htmlFor={`${annotation.id}-youtube`}>YouTube video</label>
        </div>
        <div className="input">
          {annotation.youtubeId ? (
            <ul className="elements chips chips-small">
              <li>
                <Chip
                  label={
                    <a
                      href={`https://www.youtube.com/watch?v=${annotation.youtubeId}`}
                      target="_blank"
                      rel="noopener"
                    >
                      {annotation.youtubeId}
                    </a>
                  }
                  thumbUrl={`https://i.ytimg.com/vi/${annotation.youtubeId}/default.jpg`}
                  removeLabel="Remove YouTube video"
                  onRemove={() => onChange({ youtubeId: null })}
                />
              </li>
            </ul>
          ) : (
            <div className="flex flex-nowrap">
              <input
                id={`${annotation.id}-youtube`}
                type="url"
                className={`text fullwidth${youtubeError ? " error" : ""}`}
                placeholder="https://www.youtube.com/watch?v=…"
                aria-invalid={youtubeError}
                aria-describedby={
                  youtubeError ? `${annotation.id}-youtube-error` : undefined
                }
                value={youtubeDraft}
                onChange={(e) => {
                  setYoutubeDraft(e.target.value);
                  setYoutubeError(false);
                }}
                onKeyDown={(e) => {
                  if (e.key === "Enter") {
                    e.preventDefault();
                    setYoutube();
                  }
                }}
              />
              <button type="button" className="btn" onClick={setYoutube}>
                Add
              </button>
            </div>
          )}
          {youtubeError && (
            <ul className="errors" id={`${annotation.id}-youtube-error`}>
              <li>That isn’t a YouTube video URL.</li>
            </ul>
          )}
        </div>
      </div>
    </div>
  );
}
