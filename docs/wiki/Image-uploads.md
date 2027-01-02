Photographers, stock photo agencies and image editors often write details into an image file, such as a caption or a copyright notice. When you upload an image, the site copies those details into the image's fields. This happens in the **Images**, **Portraits** and **Wide Portraits** asset containers.

The site fills only empty fields. If you replace a file, the image keeps everything you have already entered. You can change any copied value.

## Check these after you upload

- **Alt text**: the site uses the alt text in the file. If there is none, it uses the title in the file. Read it, and correct it if it does not describe the image.
- **Image Content Origin and Transparency**: the site fills this only when the file gives one clear answer. Otherwise, answer the questions yourself.
- **Location**: the site fills this only when the city and state in the file match a location on the list exactly.

## Details the site copies

| Section | Fields |
| --- | --- |
| Main fields | Title (or the headline, if the file has no title), alt text, caption, creator, date taken, location |
| Image Content Origin and Transparency | Digital source type, AI system, AI system version |
| What the Image Shows | Extended description, keywords (with the names of events, organizations and products), artwork shown |
| Rights and Licensing | Credit line, source, copyright notice, copyright owner, usage terms, license link, licensor, licensor link, supplier, stock photo number, other restrictions, permission for AI training and data mining |
| Editors Only | GPS coordinates, people shown, their ages, ethnicity and other facts about them, age of the youngest person shown, model releases, property releases |

The last three sections start closed. Select a section's heading to open it.

## Details the public never sees

The fields in the **Editors Only** section are for people who sign in to the Control Panel. The site never puts them on a page, in search results, in the structured data that search engines read, or in an API response.

## What happens to the file

After the details are copied, the site prepares the file itself. A large photo can take several seconds.

- **Size**: a very large image in **Images** is reduced until it only just covers 5120 x 3840 pixels.
- **Color**: an image in Display P3, Adobe RGB, CMYK or another color profile is converted to sRGB, so every browser shows the right colors.
- **Orientation**: a photo stored on its side is turned upright.
- **File size**: JPEG, PNG and GIF files are made smaller. A PNG keeps all its colors.
- **Private details**: the camera, serial number, location, thumbnail and edit history are removed. The photographer, copyright, licensing and AI statements stay in the file.

Each program may take 60 seconds on an image you upload, and 10 minutes when a command or an import runs it. One that takes longer is stopped, and the image is stored larger.

The original file is not kept. An upload never fails because of these steps: a step that cannot run is skipped, and a warning in the log names the image. If the details cannot be copied to the image's fields, the file keeps them.

### Programs the server needs

| Program | Used for |
| --- | --- |
| `jpegoptim` | JPEG |
| `optipng` | PNG |
| `gifsicle` | GIF |

Check that the server has them, as the user the site runs as:

```bash
jpegoptim --version
optipng --version
gifsicle --version
```

Each prints a version number. Without a program, its images are stored larger, but are still converted and cleaned. Where the programs are not on the web server's path, set `IMAGE_PROGRAM_DIRECTORY` in `.env` to the directory that holds them.

### Images uploaded before

Print what would change in the images already stored:

```bash
php artisan assets:process-images
```

Back up the asset disk, then store the changes with `php artisan assets:process-images --write`. A second run changes nothing. The command names each image whose program took too long.

## Portraits without answers

A portrait asks when it was taken, whether it was taken in a studio, whether a studio portrait has a white background, and which way its subject faces. An imported portrait can lack these answers. To list the portraits that do, in `portraits` and `portraits_wide`, run:

```bash
php artisan portraits:audit-answers
```

Each line names a portrait and the fields without an answer. The command changes nothing.

A newly uploaded portrait has to answer the questions that apply, and name the place it was taken, before it saves. An imported portrait, or one uploaded earlier, saves without them. An answer that is given cannot be cleared while its question applies. An imported portrait whose file is overwritten, or replaced with its details copied, still counts as imported.
