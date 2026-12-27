The Control Panel roles are defined in [`resources/users/roles.yaml`](https://github.com/UAMS-Web/uams-statamic/blob/main/resources/users/roles.yaml). This page lists each role and what it grants. Super users are not on this list: they hold every permission.

## The roles

| Role | Handle | What it grants |
| --- | --- | --- |
| Editor | `editor` | Pages, the main navigation, the configuration and social media globals, the files, images and social images assets, and managing the JSON-LD cache, on the main site. |
| Marketeer | `marketeer` | The redirects and SEO globals, on the main site. |
| User management | `user_management` | Viewing, creating, editing and deleting users, changing passwords, and assigning roles and groups. |
| Form editor | `form_editor` | Configuring forms and form fields, with access to every site so a form on any site can be edited. No Control Panel content. |
| Contributor | `contributor` | Viewing, editing and creating posts, on the main site. |
| People editor | `people_editor` | Viewing, editing and creating `people` entries, on the main site. No publishing. |
| List manager | `list_manager` | The lookup lists and lookup options, and the tagged URL parameters global, on the main site. |
| Listings manager | `listings_manager` | Managing the Google Business Profile listing sync, on the main site. |
| Clinical location editor | `clinical_location_editor` | Viewing and editing `clinical_locations` entries, on the health site. No creating, deleting or publishing. |

## Clinical location editor

This is the only role that grants a `clinical_locations` permission, and no other role may gain one (decided on [UAMS-Web/uams-statamic#2077](https://github.com/UAMS-Web/uams-statamic/issues/2077)). The role alone does not say which locations a member may edit. A member is limited to the locations of the organizations their user group names, so give the role to a user group whose `organizations` field is set, one clinic at a time as each clinic names its editors. A member whose groups name no organization can edit no location.

## Reference

- [`resources/users/roles.yaml`](https://github.com/UAMS-Web/uams-statamic/blob/main/resources/users/roles.yaml)
- [`tests/Feature/Config/ClinicalLocationEditorRoleTest.php`](https://github.com/UAMS-Web/uams-statamic/blob/main/tests/Feature/Config/ClinicalLocationEditorRoleTest.php) fails if another role gains a `clinical_locations` permission.
