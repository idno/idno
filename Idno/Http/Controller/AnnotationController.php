<?php

declare(strict_types=1);

namespace Idno\Http\Controller;

use Idno\Common\Entity;
use Idno\Http\Controller\Permalink\Annotations;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageRenderer;
use Idno\Http\Page\RoutedByLegacyTable;
use Idno\Http\Page\SiteAddresses;
use Idno\Http\Page\SitePage;
use Idno\Security\SitePermission;
use Idno\Templating\TemplateTranslation;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The annotation pages of a post: the list of its annotations and one annotation (under the post's address and under `/view/<id>`), the like and the reply a
 * member makes (`/annotation/post`, a fixed address), the delete of an annotation, and the redirect of an annotation's address in a layout the site no longer has. They have no `#[Route]`: a post's address is
 * registered by the content types and the plugins when the site boots, so the legacy route table says which requests are these pages' and hands them
 * to these actions (`#[RoutedByLegacyTable]`); the placeholders core registers in the table name the actions.
 */
#[AsController]
final class AnnotationController
{
    /**
     * Keeps the renderer, the annotation service, the site's addresses and the translation that the pages use.
     */
    public function __construct(
        private readonly PageRenderer $renderer,
        private readonly Annotations $annotations,
        private readonly SiteAddresses $addresses,
        private readonly TemplateTranslation $translation,
    )
    {
    }

    /**
     * The annotations of a post (arguments `[post, annotation?]`), or one of them. A post that is not there, and one the viewer may not read, are the same answer:
     * the site's missing-content page (410): the finders leave out a post the viewer's read groups do not name, and the post's own `canRead()` is asked again
     * here, so that a post is never described to a viewer who may not read it.
     */
    #[SitePage(name: 'Idno\Pages\Annotation\View')]
    #[RoutedByLegacyTable(route: 'idno_annotations')]
    public function show(PageContext $page): Response
    {
        $entity = $this->readableEntityOf($page);
        if ($entity === null) {
            return $this->renderer->gone($page);
        }
        $page->setOwner($this->annotations->owner($entity));

        $id = (string) ($page->arguments()[1] ?? '');
        if (!in_array($id, ['', '0'], true)) {
            return $this->one($page, $entity, $id);
        }

        return $this->list($page, $entity);
    }

    /**
     * A GET of the address a like or a reply is posted to sends the visitor back to the page they came from.
     */
    #[Route('/{lead}annotation/post{slash}', name: 'idno_annotation_post', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Annotation\Post')]
    public function backFromPost(PageContext $page): Response
    {
        return $this->renderer->redirect($page, $this->addresses->back($page));
    }

    /**
     * A member's like or reply on the post `object` names (a like is a toggle: a second one takes the first away). A post that is not there, and one the
     * member may not read, are the same answer, the missing-content page (410), before anything is stored. A script's request is answered with the number
     * of likes the post has now and its words; any other with the post's comments.
     */
    #[Route('/{lead}annotation/post{slash}', name: 'idno_annotation_post_save', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['POST', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Annotation\Post', methods: ['POST'])]
    #[IsGranted(SitePermission::WRITE)]
    public function post(PageContext $page): Response
    {
        $post = $this->annotations->byId($page->text('object'));
        if ($post === null || !$this->annotations->canRead($post)) {
            return $this->renderer->gone($page);
        }
        $type = $page->text('type') === 'like' ? 'like' : 'reply';

        $this->annotations->annotate($post, $type, $page->text('body'));

        if ($page->isXhr()) {
            $likes = $this->annotations->likeCount($post);
            $response = new JsonResponse(['number' => $likes, 'text' => $this->translation->plural('%d star', '%d stars', $likes)]);
            $response->headers->set('X-Content-Type-Options', 'nosniff');

            return $response;
        }

        return $this->renderer->redirect($page, $this->annotations->displayUrl($post) . '#comments');
    }

    /**
     * What a POST to an annotation's delete address does: the post's editor, or the annotation's author, removes the annotation (the editor saves the post
     * as themselves, an author who may not edit it saves it for that removal alone); whoever asked is sent back to the post's comments.
     * Nothing is changed before the rights are known, and a post the viewer may not read is answered as a missing one is.
     */
    #[SitePage(name: 'Idno\Pages\Annotation\Delete', methods: ['POST'])]
    #[RoutedByLegacyTable(route: 'idno_annotation_delete')]
    #[IsGranted('ROLE_USER')]
    public function delete(PageContext $page): Response
    {
        $entity = $this->readableEntityOf($page);
        if ($entity === null) {
            return $this->renderer->gone($page);
        }

        $posted = $page->input('permalink');
        $permalink = is_string($posted) ? $this->decoded($posted) : '';
        if (in_array($permalink, ['', '0'], true)) {
            // the annotation the address names, as the post stores it, else the address it would have now
            $id = (string) ($page->arguments()[1] ?? '');
            $permalink = $this->annotations->keyOf($entity, $id) ?? $this->annotations->url($entity) . '/annotations/' . $id;
        }
        if ($this->annotations->canEditAnnotation($entity, $permalink)) {
            // the post's editor saves the post as themselves; an author who may not edit it saves it for the removal of their own annotation alone
            if ($this->annotations->canEdit($entity)) {
                $this->annotations->remove($entity, $permalink);
            } else {
                $this->annotations->removeAsAuthor($entity, $permalink);
            }
        }

        return $this->renderer->redirect($page, $this->annotations->url($entity) . '#comments');
    }

    /**
     * An annotation's address in a layout the site no longer has (`/YYYY/MM/<slug>/annotations/<id>` and the one with the day), sent permanently to the address
     * the annotation has: a link made then keeps working. The target is built from the post, never from the request; a post that is not there and one the viewer
     * may not read are the same answer (410).
     */
    #[SitePage(name: 'Idno\Legacy\Placeholder\AnnotationOtherLayout')]
    #[RoutedByLegacyTable(route: 'idno_annotation_other_layout')]
    public function otherLayout(PageContext $page): Response
    {
        $entity = $this->readableEntityOf($page);
        if ($entity === null) {
            return $this->renderer->gone($page);
        }
        $id = (string) ($page->arguments()[1] ?? '');

        return $this->renderer->redirect($page, $this->annotations->url($entity) . '/annotations/' . $id, 301);
    }

    /**
     * Draws one annotation of a post, found by its id (also when the post had another address when it was made).
     */
    private function one(PageContext $page, Entity $entity, string $id): Response
    {
        // the address the post has now first; an annotation made while the post had another address is found by its own id
        $permalink = $this->annotations->keyOf($entity, $id) ?? $this->annotations->url($entity) . '/annotations/' . $id;
        $annotation = $this->annotations->annotation($entity, $permalink);
        $subtype = $this->annotations->subtype($entity, $permalink) ?? false;

        $page->setPermalink();

        return $this->renderer->page($page, [
            'title' => $this->annotations->title($entity),
            'body' => $this->renderer->template('entity/annotations/shell', ['annotation' => $annotation, 'subtype' => $subtype, 'permalink' => $permalink, 'object' => $entity]),
            'description' => $this->annotations->shortDescription($entity),
        ]);
    }

    /**
     * Draws all the annotations of a post: the likes as one group on the built-in look, every other annotation by itself, and as plain items for an RSS list.
     */
    private function list(PageContext $page, Entity $entity): Response
    {
        $type = $this->annotations->templateType();
        $rss = $type === 'rss';
        $body = '';
        $items = [];
        $all = $this->annotations->all($entity);
        // the built-in look draws a post's likes as one group, above the other responses (every other type lists each annotation, as before)
        if ($type === 'default' && isset($all['like']) && is_array($all['like']) && $all['like'] !== []) {
            $likes = $all['like'];
            unset($all['like']);
            $body .= $this->renderer->template('entity/annotations/shell', ['annotation' => reset($likes), 'subtype' => 'like', 'permalink' => array_key_first($likes), 'group' => $likes, 'object' => $entity]);
            $this->annotations->forgetTemplateVariables(['annotation', 'annotation_permalink', 'annotations', 'action', 'subtype', 'permalink', 'group']);
            array_push($items, ...array_values($likes));
        }
        foreach ($all as $subtype => $list) {
            foreach ($list as $permalink => $annotation) {
                $body .= $this->renderer->template('entity/annotations/shell', ['annotation' => $annotation, 'subtype' => $subtype, 'permalink' => $permalink, 'object' => $entity]);
                // what the shell drew is not left on the page; an RSS list does not name the post either (it lists the annotations)
                $this->annotations->forgetTemplateVariables(['annotation', 'annotation_permalink', 'annotations', 'action', 'subtype', 'permalink', ...($rss ? ['object'] : [])]);
                $items[] = $annotation;
            }
        }

        $vars = [
            'title' => $this->annotations->listTitle($entity),
            'body' => $body,
            'description' => $this->annotations->shortDescription($entity),
        ];
        if ($rss) {
            $vars = ['annotations' => $items] + $vars;
        }

        return $this->renderer->page($page, $vars);
    }

    /**
     * The post the request's first argument names, or null when there is none or the viewer may not read it.
     */
    private function readableEntityOf(PageContext $page): ?Entity
    {
        $key = (string) ($page->arguments()[0] ?? '');
        // (the legacy pages asked `empty()` of the argument: '0' is no address)
        $entity = !in_array($key, ['', '0'], true) ? $this->annotations->find($key) : null;

        return $entity !== null && $this->annotations->canRead($entity) ? $entity : null;
    }

    /** What an address's `permalink` field holds: the address, written in base64 with `-_,` for `+/=`. */
    private function decoded(string $encoded): string
    {
        return (string) base64_decode(strtr($encoded, '-_,', '+/='));
    }
}
