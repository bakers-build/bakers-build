---
title: Code areas
description: Define with code_areas in which areas of the repository a review counts a ticket's changed files and lines.
---

# Code areas

A review shows [how much code changed per area](/skills-and-workflows/ticket-metrics#measurement-definitions). Without `code_areas`, each top-level folder is an area and files in the repository root count as `root`. Define your own areas by path:

```js
code_areas: {
  generated: ['src/api/types.generated.ts'],
  tests: ['tests', '**/tests/**'],
  app: ['src'],
  docs: ['docs', '*.md'],
},
```

- Each file counts once, in the first area that matches. Files matching none count as `other`.
- Paths are [Git pathspecs](https://git-scm.com/docs/gitglossary#Documentation/gitglossary.txt-aiddefpathspecapathspec) in glob mode, relative to the repository root: `docs` takes the whole folder, `*.md` only files in the root, `**/*.md` every one.
- Known lock files, such as `package-lock.json` or `composer.lock`, always count as `generated`. Add other generated files under that key; it is checked before all other areas.
- A name has up to 36 lowercase letters, digits and `_`, and starts with a letter. `other` and `root` are reserved.

Update every runner of the project before you add the key: a runner that does not know it refuses the file.
