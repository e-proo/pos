# PDF.js (Mozilla)
Vendored from the official npm package `pdfjs-dist@6.5.438`, legacy build.
The two JavaScript modules are unmodified except for removal of source map references
if distributed without the optional maps. Apache-2.0 license is included.
Used exclusively to rasterize the locally generated customer receipt PDF for an exact
on-screen preview. No internet request or uploaded document is needed.

The modules are served with a `.js` extension for servers that do not configure
a MIME type for `.mjs`. The code is loaded as ES modules, including the worker.
