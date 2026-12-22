# Files and uploads

This page shows you how to take a file from a form, keep it in the site's file store, tie it to a post so that the post's access rules protect it, show it in a template, and delete it. The Photo plugin does all of this, and the IndiePub plugin's `Service/Micropub.php` has the shortest example of storing an upload.

## Where files live

Idno keeps uploaded files in a file store: a folder on the server, or a private bucket on Amazon S3 or a service that speaks the same protocol. The administrator chooses with the `uploadpath` setting ([Keeping files in object storage](../../install/object_storage.md)). Your plugin does not care which. You never build a path to a file, and you never link to one: every file is stored under an id, and the site serves it at `/file/<id>/<name>`.

## Taking an upload

A form that takes a file posts `multipart/form-data` and carries the form token. In Twig, from the Photo plugin's form:

    <form action="{{ site_url('recipe/picture/' ~ object.getID()) }}" method="post" enctype="multipart/form-data">
        {{ form_token('/recipe/picture/' ~ object.getID()) }}
        {{ idno_include('forms/input/file', {name: 'picture', id: 'picture', accept: upload_limits().image_accept}) }}
        {{ idno_include('forms/upload/limits') }}
        <button type="submit" class="idno-btn idno-btn-primary">{{ t('Add the picture') }}</button>
    </form>

`forms/upload/limits` prints how large a file may be and stops the form in the browser when a file is too large. The server still decides.

In the controller, `$page->file('picture')` is one upload, and `$page->files('picture')` is a list of them. An `Idno\Http\Page\Upload` (not `Idno\Core\Upload`, which holds the helpers below) has `received()`, `path` (a temporary file that PHP removes when the request ends), `name`, `size` and `type`. The name is a label and never a path. The type is only what the browser said, so it never decides what a file is.

This controller adds a picture to a post. It follows the order every upload handler should:

1. Find the post and check that the member may read and edit it, before anything is stored.
2. Check that the file arrived. `Idno\Core\Upload::messageFor()` words the refusal for a person, escaped.
3. Check that it is what you want. `Upload::isShowableImage()` looks at the bytes, not the name, and `File::isFileFreeFromScriptTags()` refuses an image with a script in it.
4. Store it, attach it, save the post, and take the file back out if the save fails. The name you store a file under is the last part of its public address. `Upload::randomImageName()` gives a picture a random one with the right extension, as the Photo plugin does, so the name it had on the member's device is not published.

Here is the whole controller:

    #[AsController]
    #[IsGranted(SitePermission::WRITE)]
    final class PictureController
    {
        public function __construct(
            private readonly PageRenderer $renderer,
            private readonly SessionMessages $messages,
            private readonly TemplateTranslation $translation,
            private readonly SiteAddresses $addresses,
        )
        {
        }

        #[Route('/{lead}recipe/picture/{id}{slash}', name: 'picture', requirements: ['lead' => '/?', 'slash' => '/?', 'id' => '[A-Za-z0-9\-]+'], defaults: ['lead' => '', 'slash' => ''], methods: ['POST', 'OPTIONS'])]
        #[SitePage(name: 'IdnoPlugins\Recipe\Pages\Picture', methods: ['POST'])]
        public function __invoke(PageContext $page, string $id): Response
        {
            $post = Entity::getByID($id);
            if (!$post instanceof Entity || !$post->canRead()) {
                return $this->renderer->notFound($page);
            }
            if (!$post->canEdit()) {
                return $this->renderer->denied($page);
            }

            $upload = $page->file('picture');
            if (!$upload->received()) {
                $this->messages->addError(Upload::messageFor($upload->state, $upload->name, $upload->error));

                return $this->back($page);
            }
            if (!Upload::isShowableImage($upload->path, $upload->name) || !File::isFileFreeFromScriptTags($upload->path, $upload->name)) {
                $this->messages->addError(htmlspecialchars($this->translation->translate('That is not a picture this site can show.'), ENT_QUOTES));

                return $this->back($page);
            }

            $file = File::createFromFile($upload->path, Upload::randomImageName($upload->path, $upload->name), $upload->type, true);
            if (!$file) {
                $this->messages->addError(htmlspecialchars($this->translation->translate('This site could not store the picture.'), ENT_QUOTES));

                return $this->back($page);
            }

            $post->attachFile($file);
            if (!$post->save()) {
                $file->delete();
            }

            return $this->back($page);
        }

        private function back(PageContext $page): Response
        {
            return $this->renderer->redirect($page, $this->addresses->back($page));
        }
    }

The form token is checked before the action runs, because the page is a `#[SitePage]`. See [Pages](pages.md) and [Permissions and escaping](security.md).

`File::createFromFile($path, $name, $type, $returnObject)` copies the file into the store and returns its id, or the stored file when `$returnObject` is `true`. It returns `false` when the store could not keep it. For a picture it takes the type from the picture itself and adds a missing extension. Pass `true` as a fifth argument to remove the EXIF data of a JPEG, its location included (the Photo plugin does). When you have bytes and no file, `File::writeTmpFile($bytes)` makes a temporary file to hand to it, and you remove that file afterwards.

## Attaching a file to a post

`$post->attachFile($file)` adds the file's id, type, size and name to the post's `attachments`, and `save()` then records the post on each file. From then on the file page asks the post who may have the file: a file of a post that is not public and published is never kept by a shared cache, and a visitor who may not read the post gets the page of a file that does not exist. A file attached to no post is served to anyone who has its address, so attach a file before you show its address to anybody. On a private site a visitor who is not signed in is given no file at all.

If your post keeps files of its own beyond its attachments, thumbnails for instance, list them by overriding `getAttachedFileIDs()`, so that they get the same protection and are deleted with the post. This is the Photo plugin's rule in small:

    public function getAttachedFileIDs()
    {
        $ids = parent::getAttachedFileIDs();
        $thumb = $this->thumb;
        if (is_array($thumb) && !empty($thumb['id'])) {
            $ids[] = (string) $thumb['id'];
        }

        return array_values(array_unique($ids));
    }

## Images and thumbnails

`File::createThumbnailFromFile($path, $name, $maxDimension)` makes a smaller JPEG, PNG or GIF, turns a JPEG the right way up, stores it and returns the thumbnail's id followed by `/thumb.<extension>`. It returns `false` for any other type, and for a picture that is already small enough. Keep the id and the name apart, and build the address when you draw:

    $thumbnail = \Idno\Entities\File::createThumbnailFromFile($path, $name . '_small', 200);
    if (is_string($thumbnail) && $thumbnail !== '' && $thumbnail[0] !== '/') {
        [$thumbId, $thumbName] = explode('/', $thumbnail, 2);
        $this->thumb = ['id' => $thumbId, 'name' => $thumbName];
    }

Later, when you draw the post:

    $address = self::storedFileAddress($this->thumb['id'], null, $this->thumb['name']);

Keep ids and not addresses: `Entity::storedFileAddress($id, $stored, $name)` builds the address on the site's current `url`, so your posts follow the site if it moves. The Photo plugin's `thumbnailUrl()` is the model.

## Showing a file

For a post's attachments, `$post->getAttachments()` gives a list of maps with `_id`, `url`, `filename`, `mime-type` and `length`, and the address is already built. In a template:

    {% for attachment in object.getAttachments() %}
        <img src="{{ attachment.url|attachment_url|display_url|http_url }}" alt="">
    {% endfor %}

`attachment_url` moves the address to the site's `attachment_base_host` when the administrator set one, and `http_url` refuses anything that is not an `http` or `https` address. Escaping is Twig's.

## How a file is served

The file page, `/file/<id>` and `/file/<id>/<name>`, is the only way in. It checks the access rules above, answers range requests, and sends a picture, PDF, audio or video as its own type and everything else as a download, with `X-Content-Type-Options: nosniff` and, for everything but a PDF, a `sandbox` Content-Security-Policy. The bucket of an S3 store stays private for this reason: the site reads each file itself and sends it on.

## Size limits

The limits are PHP's: `upload_max_filesize` for one file and `post_max_size` for the whole request. A file over the first arrives as an upload that is not `received()`, whose state is `TooLarge`. A request over the second is refused before your controller runs, with a message that says how large a request may be. `Upload::maxFileSize()` and `Upload::limitSentence()` give the numbers and a sentence for a form, and `upload_limits()` in Twig gives the same.

## Deleting a file

* `$post->deleteAttachment($fileId)` deletes one attached file, and `$post->deleteStoredFiles()` every file the post keeps. Neither saves the post, and neither asks `canEdit()`: you do, first, as `/attachment/<post>/<file>` does.
* `$post->delete()` deletes the post's stored files too.
* For a file you hold by id, `File::getByID($id)` gives the stored file, and its `delete()` returns `true` or, when the store refuses, `false`. A file that is not there is not an error.

## Reading a file's bytes

A stored file has `getBytes()`, `getResource()`, `passThroughBytes()` and `write($path)`. Use them and not a path: on an S3 store the file has no path on this server.

## Where next

* [Storing and finding data](data.md): entities and their properties.
* [Pages](pages.md): controllers, routes and the form token.
* [Permissions and escaping](security.md): the checks to make before you change anything.
* [Keeping files in object storage](../../install/object_storage.md): what the administrator sets up.
