A QR code start point is a code posted at a known spot, such as a building lobby. The UAMS wayfinding app reads the code to learn where someone is standing. A phone without the app opens a page of this site that names the place.

**Do not print a code for posting yet.** A code holds the full address of its page, and the domain in that address is not settled. A test code is fine when it is taken down afterward.

## Adding a start point

A super user can do this. No [role](Roles.md) grants it.

1. In the Control Panel, open **QR Code Start Points** and create an entry.
2. In **Name**, say where the code hangs, such as "Main lobby, by the elevators". Only editors see it.
3. In **Place**, choose the building or other place from the Facilities collection. Its name shows on the page and is printed under the code.
4. Save and publish. The entry then has its **Code**, which never changes.

## Downloading the QR code

1. Open the entry's actions menu and choose **Download QR code**.
2. Choose SVG, which prints sharply at any size, or PNG.
3. Set the width, from 128 to 2400 pixels.

Scan the downloaded code with a phone before it is used. The page should name the right place.

## Taking a code down

Turn on **Retired** in the entry and save. The page then says the code is not in use, and the app no longer accepts it. Keep the entry, so that its history stays with it.

## Reference

- The address of the pages is `/campus/at/` followed by the code. It is printed on signs, so it must not change ([UAMS-Web/uams-statamic#2467](https://github.com/UAMS-Web/uams-statamic/issues/2467)).
- [`config/aether-campus-wayfinding.php`](https://github.com/UAMS-Web/uams-statamic/blob/main/config/aether-campus-wayfinding.php) holds the setting. The floor plan and place directory pages of the same add-on are off.
- The collection is defined in the [content submodule](Git-submodules.md), and its fields come from [`aether-campus-wayfinding`](https://github.com/UAMS-Web/aether-campus-wayfinding#qr-code-start-points).
