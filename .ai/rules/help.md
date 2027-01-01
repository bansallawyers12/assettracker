---
paths:
  - 'resources/help/**'
  - 'resources/views/help/**'
  - 'app/Support/HelpGuide.php'
  - 'app/Http/Controllers/HelpController.php'
  - 'resources/js/help-guide.js'
---

# Help guide

## Keep the in-app help guide current
When a change alters a user-facing workflow, button label, or accounting behaviour, update the matching topic in `resources/help/`. Also add a short note at the top of `resources/help/09-new-updates.md`, under a `##` date heading for today (newest date first). Write for end users and check labels against the current views; README and docs/ can be out of date.

## Adding a help topic
Add one Markdown file per topic to `resources/help/`, named `NN-slug.md` (the number sets order; the slug is the URL anchor). Start with a `---` front matter block of single-line `key: value` pairs: `title`, `category`, `summary`, `keywords`, `routes` (comma-separated route names, `*` allowed), `tabs` (`route.name#tab_id`), `link` (route name, optional `?query`), `link_label`, `admin_only: true`. Use `##` headings, `[text](route:name)` for app pages and `[text](help:slug)` for other topics. Exact route matches beat wildcards, longer wildcards beat shorter ones, and ties go to the earlier file. Run `tests/Feature/HelpGuideTest.php` afterwards.

## Help panel placement
The trigger is `help.partials.trigger` in the nav; the panel itself must stay outside `<nav>` in `layouts/app.blade.php` because the nav's backdrop blur traps fixed positioning. Panel content loads on demand so help text does not leak into other pages' HTML.
