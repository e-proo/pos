# Frontend source vs build output

Install the locked dependencies with `composer install` and `npm ci`, then run
`npm run build`. The Gulp build writes fingerprinted CSS, JS, and their HTML tag
fragments into the ignored `public/resources/` tree. The source PHP views render
those fragments in either debug or production mode; do not commit generated tags
into source views.

Previously Gulp inserted the generated tags directly into the tracked header,
login, configuration, and graphical-report templates. That left a dirty
checkout after a normal build and could block a fast-forward pull. Build and
distribution packaging now validate that every generated fragment points to
existing local assets. CI rejects tracked changes caused by the build.

To update an existing checkout from the old builder, preserve any real local
edits to those templates before pulling. Do not automatically restore old
generated tags after upgrading. Rebuild before opening the application. No
database changes or customer installation changes are required.
