# Multilingual (TranslatePress) guide

## Remember five things first

1. Call `multilingual-languages-list` first: which languages exist, which is the default, which modules are on, who the AI provider is, and whether any setting incurs charges automatically (see `warnings`).
2. Language codes must match exactly, including case (`zh_TW`, `en_US`, `ja`); do not lowercase them yourself.
3. TranslatePress "strings" are fragments extracted from pages, and the same text on several pages shares one entry; changing it affects every page that uses it (see `shared_by_posts`).
4. Always include the "current value" when writing (`expected_translated`, `expected_mode`／`expected_list`, `expected`); if it does not match, nothing is written, so read again and then decide.
5. AI translation costs API fees: estimate first, tell the user, then submit for approval; one page and one language at a time.

## Where TranslatePress strings come from

- TranslatePress captures a page's text into the database only when someone browses the page in a given language.
- For a new page, or one whose original text was just changed, `multilingual-post-strings-get` returns `discovered: false` or is missing strings → run `multilingual-post-discover` first.
- `post-discover` only supports published pages; it refuses when TranslatePress automatic translation is on (browsing would trigger TranslatePress's paid translation).
- Interface text of plugins and themes (buttons, form labels) is outside the scope of these tools.

## Editing translations by hand

1. `multilingual-post-strings-get` (`post_id`, `language`; add `status: [0]` to see only untranslated strings).
2. Prepare the translations; keep the HTML tags and line breaks of the original.
3. `multilingual-translations-update`: each entry has `original_id`, `translated` and `expected_translated` (the `translated` you just read; an empty string if untranslated).
   - Pass `reviewed: true` only for translations the user has confirmed (saved as 「人工審過」, human reviewed); do not pass it for your own translations (saved as 「機器翻譯」, machine translated).
   - `translated` as an empty string = clear the translation.
4. When the response has `warning` (shared string) or `skipped_conflicts` (someone else just changed it), tell the user.

## Translating a whole page with AI

1. `multilingual-ai-translate-estimate` (`post_id`, `language`): returns how many strings will be translated (`strings`), how many characters, the provider and the model. It costs nothing.
2. Tell the user the number of strings, the number of characters and the provider, and wait for the user to agree.
3. `multilingual-ai-translate-post`: same parameters as the estimate, plus `expected_strings` (`strings` from the estimate). This tool always needs site administrator approval: the first call returns an approval request number; ask the user to approve it in the admin, and after approval call again with exactly the same parameters plus `_ys_approval_id`.
4. If the number of strings at run time exceeds 110% of the number at approval, it stops (`estimate_exceeded`): estimate again and submit a new approval request.
5. By default only untranslated strings are translated (`only_status: [0]`); human-reviewed strings are never overwritten by AI. AI translations are all marked 「機器翻譯」 (machine translated), so remind the user to proofread them.
6. If you do not want to touch strings also used on other pages, pass `include_shared: false`.

## Hiding a language version of a page

1. `multilingual-post-visibility-get`: see `mode`, `list`, `hidden` for each language, and `expected`.
2. `multilingual-post-visibility-set`:
   - `inherit`: follow the content type's setting.
   - `all`: show in all languages (overrides the type setting).
   - `exclude` + `list`: hide in the listed languages.
   - `include` + `list`: show only in the listed languages.
   - Pass `expected_mode` and `expected_list` (copy them from `expected` in the get).
3. A hidden language version does not appear in lists, and opening its URL directly redirects (usually 302). It can be changed back at any time.
4. When someone is editing this post in the editor, the call is refused (`post_locked`): ask the user to close the editing screen and try again.

## Language rules for a whole content type (needs approval)

- `multilingual-type-rules-set` makes a whole batch of content disappear in a language (e.g. all posts vanish from the English version). It has a big impact on SEO and needs administrator approval by default.
- First get the current values from `content_types` in `multilingual-languages-list` and put them in `expected` (only the items you want to change).
- The site-wide redirect method (301／302／404, redirect to the parent) can only be changed in the admin.

## slug (URL slug)

- `multilingual-slug-get` reads the slug and full URL for each language (this tool exists only when the slug translation feature is on).
- This version has no tool for changing slugs: ask the user to change it in the 「翻譯 slug」 (translated slug) field on the post editing screen, and remind them that the old URL will stop working.

## After changing the original text

TranslatePress matches translations by the original text. After you change page content with other tools (GreenShift, Elementor, product descriptions), the changed passages go back to "untranslated":

1. Run `multilingual-post-discover` to detect again.
2. Check strings not yet translated with `multilingual-post-strings-get` plus `status: [0]`.

## Common responses and what to do

| Code | Meaning | What to do |
|---|---|---|
| `not_discovered` | This page has not been detected yet | Run `multilingual-post-discover` first |
| `dictionary_table_missing` | The translation table for this language has not been created | Ask the user to open "Settings → TranslatePress" and save once |
| `language_not_published` | The language code is not in the list or its case is wrong | Use the codes returned by `languages-list` |
| `translation_conflict` (`skipped_conflicts`) | The current translation differs from the one you passed | Read again and then decide; do not simply overwrite it |
| `visibility_conflict`, `type_rules_conflict` | The setting was just changed | Read again and resend |
| `tp_auto_translation_on` | TranslatePress automatic translation is on | Ask the user to turn it off first, or use the AI translation tools (which have estimates and approval) |
| `estimate_exceeded` | More strings than at approval | Estimate again and submit a new approval request |
| `approval_pending` (approval request number) | Waiting for administrator approval | Tell the user to approve it in the admin; after approval, resend with the original parameters plus `_ys_approval_id` |
| `post_locked` | Someone is editing this post | Ask that person to leave the editing screen and try again |

## Do not

- Do not guess `original_id` yourself; always get it from `post-strings-get` or `strings-search`.
- Do not submit the whole site at once; AI translation is one page and one language at a time.
- Do not describe "machine translated" as "reviewed".
- Do not call `multilingual-ai-translate-post` before the user agrees.
