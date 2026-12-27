<?php

declare(strict_types=1);

namespace Idno\Http\Page;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;

/**
 * Gives a controller argument typed PageContext the context of the request.
 */
final class PageContextResolver implements ValueResolverInterface
{
    /**
     * @param  Request          $request  The request being handled, which the context is made from
     * @param  ArgumentMetadata $argument The controller argument being resolved; only one typed PageContext is answered
     * @return iterable<PageContext> the request's context for a PageContext argument; nothing for any other
     */
    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        if ($argument->getType() !== PageContext::class) {
            return [];
        }

        return [PageContext::of($request)];
    }
}
