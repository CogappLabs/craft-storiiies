export type Rect = { x: number; y: number; width: number; height: number };

export type Mode = "region" | "pin";

export const INFO_POSITIONS = [
  "top-left",
  "top-right",
  "bottom-left",
  "bottom-right",
] as const;

export type InfoPosition = (typeof INFO_POSITIONS)[number];

export type Annotation = Rect & {
  id: string;
  text: string;
  imageIds: number[];
  audioIds: number[];
  youtubeId: string | null;
};

/** Mirrors Story::toStorage() in PHP. */
export type StoryValue = {
  assetId: number | null;
  infoJsonUrl: string | null;
  width: number | null;
  height: number | null;
  mode: Mode;
  summary: string;
  infoPosition: InfoPosition;
  regionMarkers: boolean;
  annotations: Annotation[];
};

export type AssetSummary = {
  id: number;
  title: string;
  thumbUrl: string | null;
};

export type MediaAsset = {
  id: number;
  title: string;
  kind: string;
  thumbUrl: string | null;
};

export type FieldProps = {
  inputId: string;
  value: StoryValue;
  /** Contains __ID__ in place of the asset id. */
  assetInfoJsonUrl: string;
  manifestUrl: string | null;
  asset: AssetSummary | null;
  /** Keyed by asset ID. */
  mediaAssets: Record<string, MediaAsset>;
};
