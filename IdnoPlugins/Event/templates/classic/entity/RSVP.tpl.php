<?php
$currentPage = \Idno\Core\Idno::site()->currentPage();
if (!empty($currentPage) && \Idno\Core\Idno::site()->currentPage()->isPermalink()) {
    $rel = 'rel="in-reply-to" class="u-in-reply-to"';
} else {
    $rel = '';
}
?>
<p class="p-name e-content entry-content"><data class="p-rsvp" value="<?php echo htmlspecialchars((string) $vars['object']->rsvp) ?>"><strong><?php
$rsvp_answers = ['yes' => \Idno\Core\Idno::site()->language()->_('Yes:'), 'no' => \Idno\Core\Idno::site()->language()->_('No:'), 'maybe' => \Idno\Core\Idno::site()->language()->_('Maybe:')];
echo htmlspecialchars($rsvp_answers[strtolower((string) $vars['object']->rsvp)] ?? \Idno\Core\Idno::site()->language()->_('%s:', [ucfirst((string) $vars['object']->rsvp)])) ?></strong> <?php echo $this->parseURLs($this->parseHashtags($this->sanitize_html((string) $vars['object']->body)), $rel) ?></data></p>
<?php echo $this->draw('entity/content/embed');
