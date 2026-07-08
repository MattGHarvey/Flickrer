# Flickrer To Flickr WordPress Plugin

This repository contains a WordPress plugin that sends posts to Flickr.

## Features

- Automatically uploads to Flickr when a post transitions from non-published to published.
- Adds a **Send to Flickr** button in each post editor sidebar metabox for manual sends/testing.
- Uses the first image found in post content as the upload image.
- Falls back to the featured image if no image is present in content.
- Uses post title as Flickr title.
- Uses post content stripped of HTML as Flickr description/caption.
- Derives Flickr tags from image EXIF metadata and optional default tags.

## Install

1. Copy the `flickrer-to-flickr` folder into `wp-content/plugins/`.
2. Activate **Flickrer To Flickr** in WordPress.
3. Go to **Settings -> Flickrer to Flickr**.
4. Enter your Flickr API Key and API Secret.
5. Click **Connect Flickr Account** and complete authorization.

## Usage

- For manual upload/test: edit a post and click **Send to Flickr** in the **Flickr** metabox.
- For automatic upload: publish a post (or change it from draft to published).

## Notes

- The plugin requires PHP cURL for Flickr image upload.
- EXIF tags depend on available EXIF data and the `exif` PHP extension.
- If your first image is an external URL, the plugin downloads it temporarily before upload.
- New installs default to public visibility enabled, with friend/family visibility disabled.
