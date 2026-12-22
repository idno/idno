# Storing and finding data

This page is for a plugin author who wants to keep something and read it back: a post, a record the plugin needs, or a setting. You do not write SQL or a schema. Idno stores each object as a document, and your plugin sets and reads its properties.

## Three places to keep data

| You are keeping | Use |
|---|---|
| A thing people publish or the plugin keeps many of (a post, a follower, a log line) | An entity class of your own |
| One site-wide setting an administrator chooses | `SiteSettings` (see [Pages](pages.md) for the Webhooks settings page) |
| A setting or a token that belongs to one member | An attribute on the member's `User` entity |

## An entity class

An entity is a PHP class that extends `\Idno\Common\Entity`. Give it a short, permanent name with `#[AsEntity]`, and set and read properties as you like:

    #[\Idno\Storage\Attribute\AsEntity('recipe')]
    class Recipe extends \Idno\Common\Entity
    {
    }

    $recipe = new Recipe();
    $recipe->title = 'Flatbread';
    $recipe->servings = 4;
    $recipe->save();            // returns the id, or false if it was refused

* A property you never declared is stored and comes back on the next load. Write it in plain PHP types: strings, numbers, booleans and arrays of them.
* `save()` sets `created` and `updated`, gives a new entity its `_id` and a slug made from its title, and sets its owner to the signed-in member. It refuses (returns `false`) when the signed-in member may not edit the entity: see [Permissions and escaping](security.md#who-may-do-it). Code that has no signed-in member, such as a queue listener or a console command, saves with `$entity->save(true)`, which skips that check. Do that only for records the system itself keeps (a follower, a queue entry), never to write something on behalf of a request.
* `delete()` removes it. A listener on the `delete` event can refuse; see [Events](events.md).
* The name in `#[AsEntity]` is stored with each record. Choose it once. Without the attribute the class's full PHP name is stored, and a rename orphans the data.

## Reading

All of these are static methods of the class you call them on.

| Call | Returns |
|---|---|
| `Recipe::getByID($id)` | The entity with that id, or `false`. The id is the record id (`_id`), not an address. Anything but a non-empty string finds nothing. |
| `Recipe::getOne($search)` | The first match, or `false`. |
| `Recipe::get($search, $fields, $limit, $offset)` | An array of matches, newest first. `$limit` defaults to 10, so pass the number you want. |
| `Recipe::count($search)` | How many match. |
| `Recipe::getBySlug($slug)` | The entity with that slug, or `false`. |

Each call is made for the current visitor: a post the visitor may not read is not in the answer. That is the rule that keeps private posts private, so do not work around it.

### The search array

A search is an array of field names and what they must equal:

    Recipe::get(['owner' => $member->getID(), 'publish_status' => 'published'], [], 20);

A field's value may be an array of operators instead:

| Search | Meaning |
|---|---|
| `['servings' => ['$gt' => 2]]` | greater than (`$lt`: less than) |
| `['servings' => ['$in' => [2, 4]]]` | one of these |
| `['servings' => ['$not' => 4]]` | anything but this |
| `['servings' => ['$not' => ['$in' => [2, 4]]]]` | none of these |
| `['$or' => [['servings' => 2], ['servings' => 4]]]` | either condition |
| `['$search' => ['flatbread']]` | the text appears in the entity |

A query with an operator Idno does not know, an empty `$in`, or a plain list where a value belongs, matches nothing and does not raise an error.

**A value from a request is text or nothing.** `$_GET['q']` can be an array, and an array handed to a search can mean an operator. Take request values through `PageContext::text()` and pass a string, or check `is_string()` yourself, as the bundled finders do.

### Indexed fields

A search on one field reads that field from every record of the table. For a field your pages look up all the time, such as a slug or a handle, ask the database to keep an index: [Indexed fields](indexed-fields.md).

## An entity of any class

`\Idno\Common\Entity::getByID($id)` finds a record whatever its class and returns an object of the right one.

## Settings

A site-wide setting is read and saved through `Idno\Config\SiteSettings`, which a controller or a service takes by constructor injection: `get($name)`, `set($name, $value)`, `save()`, and `isOverridden($name)` (true when the value is fixed by `config.ini` or the environment, in which case a settings page should show it and not save over it). The Webhooks plugin's `AdminController` uses all four.

A setting that belongs to one member is a property of that member's `User`:

    $user = \Idno\Core\Idno::site()->session()->currentUser();
    $user->recipe_default_servings = 4;
    $user->save();

A secret (a token for another site, say) kept this way is never printed by a template: a page's variables are printed in full by the JSON and JSONP views, so pass a template only what it shows.

## Records refer to each other by id

When one entity points to another (a reply to a post, a recipe's photo), store the other's `_id`, read with `getID()`. The address (`getURL()`) can change, and a value that is not an id grants nothing and matches nothing. To turn an address a person pasted into a record, ask `Entity::getByURL($url)`, which resolves it to a record or answers `false`. The "public id" (`publicId()`) exists for what leaves the site, such as the id a feed or another server sees; do not use it to find your own data.
