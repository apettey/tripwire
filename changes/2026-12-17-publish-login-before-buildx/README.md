# Release: Docker Hub login before Buildx

**Feature:** Release: Docker Hub login before Buildx

**Description:** The release job's Buildx setup pulled `moby/buildkit` from Docker Hub before logging in, and the
anonymous pull was refused ("authentication required"), so merging #230 made no release and no image. The job now
logs in with the repository's Docker Hub secrets first, on every main build, not only when it pushes.

**Change:** `.github/workflows/docker-publish.yml`, job `build`: the Docker Hub login step moved above
`docker/setup-buildx-action` and lost its `push == 'true'` condition (the job only runs off PRs, where the secrets
exist). Nothing visible in the app; no Settings toggle or tip (internal CI change).
