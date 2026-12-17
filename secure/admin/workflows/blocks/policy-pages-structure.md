Each line is one element: its tag, then its classes after `.`. Indentation shows what is inside what. `container` is the site's own class, if it has one.

QuickSite writes each page as blocks, and a block with nothing to say is not on the page. On a page the site already had, the blocks sit among the site's own elements, inside its first `main`, which carries the page's class; a block keeps a class the site gave it.

The cookie page. Its button and the row of the consent record are on it only on a site with a cookie banner, and show only while the banner asks visitors something. Its table has one row per stored key, then a row for each thing QuickSite itself keeps. A Set by column appears when a declared cookie names its setter; with no row at all, the line `p.qs-cookie-policy__none` stands in its place:

```
main.container.qs-cookie-policy-page
  h1
  p.qs-cookie-policy__intro
  p.qs-cookie-policy__preferences
    button.qs-consent-btn.qs-consent-btn--primary
  table.qs-cookie-policy
    thead
      tr
        th
    tbody
      tr
        td.qs-cookie-policy__key
        td
  p.qs-cookie-policy__none
  p.qs-cookie-policy__prefix-note
  section.qs-cookie-policy__oauth
    h2
    p.qs-cookie-policy__oauth-intro
    ul.qs-cookie-policy__providers
      li
        a
```

The privacy page. Each section is on it only when the site has something for it to say. A server's name is in `code`:

```
main.container.qs-privacy-policy-page
  h1
  p.qs-privacy-policy__intro
  section.qs-privacy-policy__section.qs-privacy-policy__who
    h2
    p
      a
  section.qs-privacy-policy__section.qs-privacy-policy__logs
    h2
    p.qs-privacy-policy__logs-text
      code.qs-privacy-policy__host
  section.qs-privacy-policy__section.qs-privacy-policy__collect
    h2
    table.qs-privacy-policy
      thead
        tr
          th
      tbody
        tr
          td
  section.qs-privacy-policy__section.qs-privacy-policy__sharing
    h2
    p.qs-privacy-policy__sharing-intro
    ul.qs-privacy-policy__sharing
      li
        a
  section.qs-privacy-policy__section.qs-privacy-policy__oauth
    h2
    p.qs-privacy-policy__oauth-intro
    ul.qs-privacy-policy__providers
      li
        a
  section.qs-privacy-policy__section.qs-privacy-policy__storage
    h2
    p
      a
  section.qs-privacy-policy__section.qs-privacy-policy__embeds
    h2
    p
      a
  section.qs-privacy-policy__section.qs-privacy-policy__links
    h2
    p
  section.qs-privacy-policy__section.qs-privacy-policy__rights
    h2
    p
      a
```
