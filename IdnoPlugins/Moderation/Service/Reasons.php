<?php

declare(strict_types=1);

namespace IdnoPlugins\Moderation\Service;

use IdnoPlugins\Moderation\Entities\ModerationCase;
use Idno\Templating\TemplateTranslation;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;

/**
 * The reasons a member can give for a report, and what a case ended as, in words for administrators.
 */
#[Autoconfigure(public: true)]
final class Reasons
{
    /** Reasons that sort to the top of the queue and mark the mail to administrators as urgent */
    public const URGENT = ['child-safety', 'violence', 'self-harm'];

    /**
     * Builds the service over the translation that words the reasons.
     *
     * @param TemplateTranslation $translation the site's translation, for the labels and hints
     */
    public function __construct(private readonly TemplateTranslation $translation)
    {
    }

    /**
     * Every reason, in the order the report form shows them.
     *
     * @return array<string, array{label: string, hint: string}> each reason's label and hint, by the reason's slug
     */
    public function all(): array
    {
        $t = $this->translation;

        return [
            'spam' => ['label' => $t->translate('Spam'), 'hint' => $t->translate('Ads, scams, repeated or misleading links')],
            'harassment' => ['label' => $t->translate('Harassment or bullying'), 'hint' => $t->translate('Targeting, insults, pile-ons')],
            'hate' => ['label' => $t->translate('Hate speech'), 'hint' => $t->translate('Attacks on people for who they are')],
            'violence' => ['label' => $t->translate('Violence or threats'), 'hint' => $t->translate('Threats, incitement, graphic violence')],
            'sexual' => ['label' => $t->translate('Sexual content or nudity'), 'hint' => $t->translate('Explicit or unwanted sexual material')],
            'child-safety' => ['label' => $t->translate('Child safety'), 'hint' => $t->translate('Anything that puts a child at risk')],
            'self-harm' => ['label' => $t->translate('Self-harm or suicide'), 'hint' => $t->translate('Someone may be in danger, or it is encouraged')],
            'impersonation' => ['label' => $t->translate('Impersonation'), 'hint' => $t->translate('Pretending to be someone else')],
            'privacy' => ['label' => $t->translate('Privacy or personal information'), 'hint' => $t->translate('Private details shared without consent')],
            'misinformation' => ['label' => $t->translate('False or misleading information'), 'hint' => $t->translate('Claims that are untrue and could cause harm')],
            'copyright' => ['label' => $t->translate('Copyright or trademark'), 'hint' => $t->translate("Someone's work used without permission")],
            'other' => ['label' => $t->translate('Something else'), 'hint' => $t->translate('Tell the moderators in your own words')],
        ];
    }

    /**
     * Whether this is the slug of a reason the report form offers.
     */
    public function isValid(mixed $slug): bool
    {
        return is_string($slug) && array_key_exists($slug, $this->all());
    }

    /**
     * Whether this reason marks a case as urgent.
     */
    public function isUrgent(mixed $slug): bool
    {
        return in_array($slug, self::URGENT, true);
    }

    /** The label of a reason; the slug itself for one this version does not know */
    public function label(mixed $slug): string
    {
        $all = $this->all();

        return isset($all[(string) $slug]) ? $all[(string) $slug]['label'] : (string) $slug;
    }

    /**
     * What a resolved case ended as.
     *
     * @return array<string, string> the translated name of each outcome, by the outcome's key
     */
    public function outcomes(): array
    {
        $t = $this->translation;

        return [
            'dismissed' => $t->translate('Dismissed'),
            'removed' => $t->translate('Content removed'),
            'deleted' => $t->translate('Deleted permanently'),
            'restored' => $t->translate('Content restored'),
            'banned' => $t->translate('Member banned'),
            'ban_lifted' => $t->translate('Ban lifted'),
        ];
    }

    /** The reason most reporters gave (an urgent one wins) */
    public function main(ModerationCase $case): string
    {
        $reasons = is_array($case->reasons) ? $case->reasons : [];
        $best = '';
        $score = -1;
        foreach ($reasons as $slug => $count) {
            $weight = (int) $count + ($this->isUrgent($slug) ? 100000 : 0);
            if ($weight > $score) {
                $score = $weight;
                $best = (string) $slug;
            }
        }

        return $best;
    }
}
