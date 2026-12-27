<?php

declare(strict_types=1);

namespace Idno\Templating;

use Twig\Environment;
use Twig\Node\Expression\GetAttrExpression;
use Twig\Node\Node;
use Twig\NodeVisitor\NodeVisitorInterface;

/**
 * Replaces the plain method calls of a template (`object.getTitle()`) by {@see MethodCallExpression}, which compiles them to a call of the
 * extension. It runs when a template is compiled, never when one is drawn.
 */
final class MethodCallNodeVisitor implements NodeVisitorInterface
{
    /**
     * Does nothing on the way into a node.
     */
    public function enterNode(Node $node, Environment $env): Node
    {
        return $node;
    }

    /**
     * Replaces an attribute access that is a plain method call with a method call expression; any other node is left as it is.
     */
    public function leaveNode(Node $node, Environment $env): ?Node
    {
        if ($node::class !== GetAttrExpression::class) {
            return $node;
        }
        $definedTest = $node->isDefinedTestEnabled();

        return MethodCallExpression::isPlainMethodCall($node, $definedTest) ? MethodCallExpression::from($node, $definedTest) : $node;
    }

    /**
     * Run after the visitors that Twig itself ships (priority 0 is the middle of the range).
     */
    public function getPriority(): int
    {
        return 0;
    }
}
