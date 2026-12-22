# Local POS print fonts

The four user-facing choices are based on the following open font projects. The bundled
fonts are **modified, renamed subsets** for offline Arabic/Latin browser and PDF printing:

- Tajawal: https://github.com/googlefonts/tajawal (Medium and Bold)
- IBM Plex Sans Arabic: https://github.com/IBM/plex (Regular and SemiBold)
- Noto Sans Arabic: https://github.com/notofonts/arabic (static 400 and 600)
- Cairo: https://github.com/Gue3bara/Cairo (static 400 and 600)

Original TTFs and accompanying SIL OFL 1.1 texts were taken from the matching ofl
directories in https://github.com/google/fonts. Original and derived SHA-256 fingerprints
are recorded in manifest.json. Original copyright and license texts accompany this directory.
Derivative names POS Print A–D intentionally avoid original reserved font names. The screen
shows source-family names for user identification. The generator tools/fonts/build-print-fonts.py
preserves OpenType layout features for native browser shaping, removes hinting, subsets
Latin/Arabic and punctuation, and adds aliases for missing isolated Arabic presentation
forms in Tajawal and Cairo for the jsPDF processor. No connected form is changed.
