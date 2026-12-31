# Structured content guide

Some builders store page content as a series of blocks in post meta (e.g. ys-product-builder's product pages are stored in `_ys_pb_blocks`) rather than in `post_content`. Change this kind of content with the `content-*` tools; do not force it in with `post-update`, `block-*` or `meta-*` tools.

## Workflow

1. `content-models-list`: see which models exist, which post types they apply to, and which block types they have. Before changing a type, use the `type` parameter to see its full field definitions (types, limits, options). `compact=true` lists only the field names.
2. `content-get` (`post_id`): read this post's blocks. Note the `content_hash` and the `uid` of the blocks to change. When there are many blocks, look at the summary with `summary=true` first, then read only the blocks you need with `uids`.
3. `content-update`: `post_id`, `expected_hash` (= the `content_hash` from the previous step), `ops`.
4. Look at the response: check `warnings` for content altered by sanitizing; give the user `view_url` (published) or `preview_url` (draft, requires login) to confirm. To show a draft to someone who is not logged in, use `preview-link-create`.
5. If a change was wrong: `backups` in `content-get` lists the backups taken before writes, and `content-restore` restores one (`backup_id` and `expected_hash` are both required: pick `backup_id` from `backups`, where the first entry is the newest; `expected_hash` is the `content_hash` from the same `content-get`). Restoring always needs approval, and the current content is saved once more before the restore.

## Writing ops

```json
{
  "post_id": 123,
  "expected_hash": "(content_hash from content-get)",
  "ops": [
    { "op": "update", "uid": "h1a2b3c4d5e", "data": { "title": "New title" } },
    { "op": "update", "uid": "h1a2b3c4d5e", "style": { "bg_color": "#F3F0EA" } },
    { "op": "insert", "type": "faq", "after_uid": "h9f8e7d6c5b", "data": { "head_title": "FAQ", "items": [ { "q": "Question", "a": "<p>Answer</p>" } ] } },
    { "op": "move", "uid": "h0a1b2c3d4e", "position": 0 },
    { "op": "delete", "uid": "h5e6f7a8b9c" }
  ]
}
```

- `update`: give only the fields to change. `null` = delete that field. Object fields (e.g. `cols`, `el`) merge only the sub-keys you give; list fields (e.g. `items`, `buttons`) need the whole new list: get the original list from `content-get` first, edit it, and send it all back.
- `insert`: fields you do not give use the model's default values. Set the position with one of `position` (starting at 0), `after_uid` or `before_uid`; if none is given = at the end. Old types marked `insertable: false` cannot be added.
- `move`: `position` is the position after the move.
- At most 50 operations per call, applied in order; `uid` refers to blocks that existed when this call started, so blocks added in the same call cannot be referenced by later operations.
- Only fields declared in the schema are accepted; undeclared fields, wrong types, values over the limit, values outside the options and media IDs that do not exist cause the whole batch to be rejected, and nothing is written.

## uids change

Models with `persistent_ids: false` (e.g. ys-product-builder) do not store block IDs; the uid is derived from the block's content. The uid of a changed block changes: after a successful write use the returned `uids`, or run `content-get` again; do not keep using old uids.

## Approval

- Published (or scheduled, private) posts: any change needs approval.
- Anything with `delete`: always needs approval.
- `content-restore`: always needs approval, and `backup_id` and `expected_hash` must be given.
- Changing the status of a published (or scheduled, private) post with `post-update` (e.g. back to draft) also needs approval.
- When the reply says "This operation needs approval", tell the user the request number; after approval, call again with exactly the same parameters plus `_ys_approval_id`.
- If someone else changes the content while approval is pending, resending returns `content_changed`: run `content-get` again and redo the work on the new content.

## Common errors

| Error | What to do |
|------|--------|
| `content_changed` | The content was changed after you read it; run `content-get` again |
| `ys_mcp_content_undeclared_field` | The field name is misspelled or this type has no such field; see the schema in `content-models-list` |
| `ys_mcp_content_type_error`, `too_long`, `out_of_range`, `bad_image` | The value's type, length, range or media ID is wrong |
| `ys_mcp_content_uid_not_found` | The uid is out of date (the block was changed) or was deleted by an earlier operation in the same call (the message says 「已刪除」, deleted); run `content-get` again |
| `ys_mcp_content_busy` | The same post is being written by another request; wait a moment, run `content-get` again and redo the work on the new content |
| `ys_mcp_masked_value` | The value contains a masked string (`[ys-mcp-masked…]`), which is not the real value; give the actual content or leave that field unchanged |
| `ys_mcp_content_backup_required` | `content-restore` needs `backup_id` (`backups` in `content-get`) |
| `ys_mcp_content_model_required` | This type has more than one model; pass `model` |
| `ys_mcp_content_unchanged` | The result is the same as the current content, so there is no need to write |
| `ys_mcp_content_sanitize_dropped` | This post has blocks the model does not recognize, and sanitizing would lose content, so YS MCP does not write; ask the user to check in the admin |
| `ys_mcp_post_locked` | Someone is editing this post in the admin; wait until they save and leave |
| `ys_mcp_content_render_failed` | Front-end rendering failed after the write, and usually the original content has already been written back; when the message says the content was changed by someone else and was not written back, tell the user the backup number and ask them to check before deciding whether to run `content-restore` |

## Notes for ys-product-builder

- `title` in the Hero series (hero-split, hero-gallery, hero-full, hero-wide) can use `<br>`, `<strong>`, `<em>`, `<span class>`, `<sup>`, `<sub>` and `<wbr>`; other title fields are plain text. `subtitle`, `desc`, `head_desc`, `content`, `outro` and the FAQ's `a` can use ordinary paragraph HTML.
- Use `#RRGGBB` for colors; write sizes as number + unit (`84px`, `2rem`).
- `el` holds element-level styles, keyed by field name (e.g. `head_title`; the icon of the 1st card is `items__0__icon`).
- The plugin's sanitizing discards style keys it does not recognize: when `warnings` contains "is not part of this change, but the model’s sanitizing also changes", tell the user that those old settings will be removed (pressing save in the admin does the same).
- Product card fields (`extras.values.card`) and series settings (`extras.values.series`) are view only; ask the user to change them in the admin.
