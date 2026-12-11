Self-hosted fonts for the kiosk pages (safetyInstructions item 11).

  dm-sans-latin.woff2 / dm-sans-latin-ext.woff2
      DM Sans, one VARIABLE file per character subset (weights 400 to 700, optical size 9..40).
  dm-serif-display-latin.woff2 / dm-serif-display-latin-ext.woff2
      DM Serif Display, regular (400).

Source: Google Fonts, version v17 (downloaded 2026-11-26), unchanged.
License: SIL Open Font License 1.1 (OFL-DM-Sans.txt, OFL-DM-Serif-Display.txt in this folder).
The OFL allows use and redistribution with the page as long as the license text stays with the
fonts. Do not delete the two OFL files.

"latin" covers Italian, English, French, German, Spanish and the other western European
languages. "latin-ext" adds letters such as the Polish, Czech and Turkish ones, for guests'
names. The browser downloads a file only when a character on the page needs it.
Names in Greek, Cyrillic or other scripts fall back to the system font.

The @font-face rules are in main/css/fonts.css.
