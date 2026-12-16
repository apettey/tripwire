# CI: log in to Docker Hub before pulling the PHP image

**Date:** 2026-12-16

## Description

CI's "PHP syntax" job pulled `php:<version>-cli-alpine` from Docker Hub anonymously, so on GitHub's shared runners it
failed with Docker Hub's rate limit (429) or an authentication error (PR #230). It now logs in with the repository's
Docker Hub account first.

## Settings

No toggle: CI only, nothing users see.

## Change

- `.github/workflows/ci.yml`, job `php`: a `docker/login-action` step (same pinned version as `docker-publish.yml`)
  with the existing `DOCKERHUB_USERNAME` / `DOCKERHUB_TOKEN` secrets, before `docker run`. It is skipped when the
  username secret is empty (PRs from forks; Dependabot PRs, which only get Dependabot secrets), so those pull
  anonymously as before.
- `docker/README.md` (Publishing > One-time setup): says the job uses the secrets, and that adding the same two
  secrets as Dependabot secrets covers Dependabot PRs.
- No new secrets, hosts or permissions; the token was already used by the image publish on `main`.
