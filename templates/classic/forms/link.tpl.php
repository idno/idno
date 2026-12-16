<?php

    // Generate a unique ID for this form and link
    $uniqueID = uniqid('f');

    // A link is sent as a POST, from a hidden form that holds the form token, unless it was asked for as GET: then it is a plain link, with no
    // form and no token. A browser sends a form with any other method as a GET, the token in the address, so anything else is drawn as a POST.
    $isPlainLink = \Idno\Core\Actions::linkMethod($vars['method'] ?? '') === 'GET';

    // The address, class, title and confirmation text are printed escaped. The label is markup
    // on purpose (callers pass an icon and text), so it is printed as given.
    $linkUrl = \Idno\Core\UrlValidator::linkUrl($vars['url'] ?? '');

    // The confirmation text is one single-quoted JavaScript string, then escaped for the attribute it is in.
    $confirmJs = "'" . strtr((string) ($vars['confirm-text'] ?? ''), ['\\' => '\\\\', "'" => "\\'", "\r" => '\\r', "\n" => '\\n', "\u{2028}" => '\\u2028', "\u{2029}" => '\\u2029']) . "'";

if ($isPlainLink) {
    $onclick = !empty($vars['confirm']) ? 'return confirm(' . htmlspecialchars($confirmJs, ENT_COMPAT | ENT_SUBSTITUTE) . ');' : '';
} else if (!empty($vars['confirm'])) {
    $onclick = "if (confirm(" . htmlspecialchars($confirmJs, ENT_COMPAT | ENT_SUBSTITUTE) . ")) { var f = document.getElementById('" . $uniqueID . "'); if (f) { f.submit(); } return false; } else { return false; } ";
} else {
    $onclick = "var f = document.getElementById('" . $uniqueID . "'); if (f) { f.submit(); } return false; ";
}

// The spacing is what the link has always drawn (a form link: the data-form-id, then each optional attribute between spaces).
$attributes = ' ';
if (!$isPlainLink) {
    $attributes .= 'data-form-id="' . $uniqueID . '" ';
}
if (!empty($vars['class'])) {
    $attributes .= ' class="' . htmlspecialchars((string) $vars['class'], ENT_QUOTES) . '" ';
}
$attributes .= ' ';
if (!empty($vars['title'])) {
    $attributes .= ' title="' . htmlspecialchars((string) $vars['title'], ENT_QUOTES) . '" ';
}
$attributes .= ' href="' . htmlspecialchars($linkUrl, ENT_QUOTES) . '"';
if ($onclick !== '') {
    $attributes .= ' onclick="' . $onclick . '"';
}

?>
<a<?php echo $attributes ?>><?php echo ($vars['label'])?></a>
<?php

if (!$isPlainLink) {

    ob_start();

?>
<form action="<?php echo htmlspecialchars($linkUrl, ENT_QUOTES) ?>" style="display: none; margin: 0; padding: 0" id="<?php echo $uniqueID?>" method="POST">
    <textarea name="json"><?php echo htmlspecialchars(json_encode($vars['data']))?></textarea>
    <?php echo  \Idno\Core\Idno::site()->actions()->signForm($linkUrl);?>
</form>
<?php

    $form = ob_get_clean();
if (\Idno\Core\Idno::site()->currentPage()->xhr) {
    global $template_postponed_link_actions; // HORRIBLE HACK, to allow links to be active in xhr inserted controls. There *must* be a better way.

    if (empty($template_postponed_link_actions))
        $template_postponed_link_actions = "";

    $template_postponed_link_actions .= $form;
} else {
    \Idno\Core\Idno::site()->template()->extendTemplateWithContent('shell/form-data', $form);
}

}

    // Prevent scope pollution
    unset($this->vars['confirm-text']);
    unset($this->vars['class']);
    unset($this->vars['confirm']);
    unset($this->vars['url']);
    unset($this->vars['method']);
    unset($this->vars['data']);
    unset($this->vars['label']);
    unset($this->vars['id']);
