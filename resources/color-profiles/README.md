<!-- cspell:ignore CGATS saucecontrol srgb -->

# Color profiles

`App\Services\Assets\ImageNormalizer` converts uploaded images to sRGB with these files, so every server gives the same result.

| File | Used for | Original name | Git blob |
| --- | --- | --- | --- |
| `srgb.icc` | the profile every converted image is stored with | `sRGB-v2-magic.icc` | `b29f729dbff1d6eae55aa62418f79b42b1fce9e8` |
| `press.icc` | the starting point for a CMYK image that carries no profile (the US press standard CGATS TR 001) | `CGATS001Compat-v2-micro.icc` | `b5a73495bfc7509837b300800d8197d94e83fab7` |

Both come from [saucecontrol/Compact-ICC-Profiles](https://github.com/saucecontrol/Compact-ICC-Profiles) at commit `bdd84663061bc4ae95ca70decff54f581e27f702`, which releases them under [CC0 1.0](https://creativecommons.org/publicdomain/zero/1.0/). They are unchanged.
