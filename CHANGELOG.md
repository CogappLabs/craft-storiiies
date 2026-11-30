# Changelog

## Unreleased

- Serve asset images as IIIF level 0 tiles, cut by a queue job when a story is saved, so zooming into a large image only loads what's on screen and public requests never resize images.
- Add field settings for the volumes images come from, and the filesystem tiles are published to (for multi-server hosts).
- Draft and revision manifests for users who can view them; revisions are read-only in the CP.
- Keyboard placement, translations, GraphQL type, and support for IIIF Image API 2 servers.
- Pass `regionPadding` to StoriiiesViewer.

## 0.1.0 - 2026-11-30

- Initial release: Storiiies field with region and pin annotations, image, audio and YouTube media, IIIF manifest and level 0 image endpoints.
