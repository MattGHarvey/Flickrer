# Flickerer WordPress Plugin

This repository contains a WordPress plugin that sends posts to Flickr.

## Get Flickr API Credentials

You need a Flickr API Key and API Secret before this plugin can connect.

1. Sign in to Flickr with the account you want this plugin to post to.
2. Open the Flickr App Garden create page: https://www.flickr.com/services/apps/create/
3. Create a new app (for personal use, choose the non-commercial option).
4. Fill in the app name and description, then submit.
5. After the app is created, open your app details page and copy the **Key** and **Secret**.
6. In WordPress, go to **Settings -> Flickerer** and paste those values into **API Key** and **API Secret**.

Tip: you can see all your Flickr apps later at https://www.flickr.com/services/apps/by/me

## Features

- Automatically uploads to Flickr when a post transitions from non-published to published.
- Scheduled uploads are skipped when an upload is already recorded, and a per-post lock prevents overlapping scheduled sends.
- Adds a **Send to Flickr** button in each post editor sidebar metabox for manual sends/testing.
- Above individual post content, administrators can find an existing Flickr photo or view the photo already associated with the post.
- Uses the first image found in post content as the upload image.
- Falls back to the featured image if no image is present in content.
- Uses post title as Flickr title.
- Uses post content stripped of HTML as Flickr description/caption.
- Derives Flickr tags from image EXIF metadata and optional default tags.

## Install

1. Copy the `flickerer` folder into `wp-content/plugins/`.
2. Activate **Flickerer** in WordPress.
3. Go to **Settings -> Flickerer**.
4. Enter your Flickr API Key and API Secret.
5. Click **Connect Flickr Account** and complete authorization.

## Usage

- For manual upload/test: edit a post and click **Send to Flickr** in the **Flickr** metabox.
- For automatic upload: publish a post (or change it from draft to published).
- To associate an existing Flickr photo, open the individual post while logged in as an administrator and click **Find matching Flickr photo**. The first post image (or featured image fallback) must contain an EXIF `DateTimeOriginal` timestamp. A match requires the same title (ignoring case, whitespace, and common apostrophe variations) and exact capture date and time, and must be unique in the connected Flickr account. Existing associations are never replaced by this action. The Flickr link is shown only to administrators.
- To set or correct an association manually, use **Set or change Flickr photo** above the post and enter a numeric photo ID or a full Flickr photo-page URL (not a `flic.kr` short link). This saves the supplied ID without checking that the photo exists or belongs to the connected account; verify the resulting link.
- To remove an association, click **Clear Flickr photo ID** above the post or below **Send to Flickr** in the post editor's **Flickr** metabox. This does not delete the Flickr photo or its upload history; the post can then be matched again.
- Hover over or keyboard-focus the Flickr link to preview the associated photo. The preview requires the connected Flickr account to have access to the photo.
- Use the **Previous post** and **Next post** links beside the Flickr controls to move between adjacent posts.
- In **Settings -> Flickr Photo Matches**, browse published posts by matched or unmatched status. Select unmatched posts on the current page and choose **Match selected posts**; keep the page open while each result is reported. The same title and capture-time rules apply, and existing associations are never replaced. Posts without a usable image are shown but cannot be matched.
- On the matches page, use WordPress **Screen Options** to change the number of posts shown per page. This setting is saved per user.

## Notes

- The plugin requires PHP cURL for Flickr image upload.
- EXIF tags depend on available EXIF data and the `exif` PHP extension.
- Matching also requires the `exif` PHP extension and an image with its original capture timestamp. Missing, imprecise, or ambiguous matches are not associated.
- Page caches must bypass caching for logged-in administrators so that admin-only controls and links are never served to visitors.
- If your first image is an external URL, the plugin downloads it temporarily before upload.
- New installs default to public visibility enabled, with friend/family visibility disabled.
