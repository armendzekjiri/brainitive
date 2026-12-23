# Release v1.56.1

The Docker image of v1.56.0 was never published: its build failed on the PHP redis extension (phpredis 6.4.0
does not build with the `install-php-extensions` of our pinned base image). Production (not Docker) deployed fine.

- `Dockerfile`: `redis-6.3.0` instead of the newest. Checked in the pinned base image: all ten extensions install.
- Changelog entry v1.56.1, so the image gets `:1.56.1`, `:1.56` and `:latest`.

To confirm after the merge: the Release workflow on `main` is green and `docker pull` gives 1.56.1.
