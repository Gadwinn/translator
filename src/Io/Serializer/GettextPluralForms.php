<?php

declare(strict_types=1);

namespace G\Translator\Io\Serializer;

use G\Translator\Enum\PluralCategory;

/**
 * Gettext plural rule of a language: the `Plural-Forms` header to write
 * in a PO file, and the CLDR category held by each `msgstr[i]`.
 *
 * Used by `PoSerializer` when a bag has no usable `Plural-Forms`, i.e.
 * when its plural forms are keyed by CLDR category (built by hand or
 * returned by an AI provider). The rules are those of
 * `CldrPluralResolver`, written as gettext expressions; the table is
 * duplicated by design, since `Io` MUST NOT depend on `Runtime` (the
 * test suite checks the two against each other for every language).
 *
 * @internal
 */
final readonly class GettextPluralForms
{
    private const string ONE_OTHER = 'one other';
    private const string ONE_FEW_OTHER = 'one few other';
    private const string ONE_FEW_MANY = 'one few many';
    private const string ONE_MANY_OTHER = 'one many other';
    private const string ONE_TWO_FEW_OTHER = 'one two few other';
    private const string ONE_TWO_FEW_MANY_OTHER = 'one two few many other';
    private const string ZERO_ONE_OTHER = 'zero one other';
    private const string ALL = 'zero one two few many other';

    /** The Slavic "2 to 4, but not 12 to 14" rule. */
    private const string ENDS_IN_2_TO_4 = 'n%10>=2 && n%10<=4 && (n%100<10 || n%100>=20)';

    /**
     * @var non-empty-string The most common rule, also used for an unknown language.
     */
    private const string DEFAULT_EXPRESSION = 'n != 1';

    /**
     * Languages, categories in the order of the form indices, expression.
     * A language listed twice has a short rule, used when the bag holds
     * no form for the category it leaves out (the French "many" of
     * exact millions).
     *
     * @var list<array{non-empty-string, non-empty-string, non-empty-string}>
     */
    private const array RULES = [
        [
            'bm bo dz hnj id ig ii in ja jbo jv jw kde kea km ko lkt lo ms my nqo osa sah ses sg su th to tpi wo yo '
            . 'yue zh',
            'other',
            '0',
        ],
        [
            'ak am as bho bn csw doi fa ff fr gu guw hi hy kab kn kok ln mg nso pa pcm pt si tg ti vi wa zu',
            self::ONE_OTHER,
            'n > 1',
        ],
        [
            'af an asa ast az bal bem bez bg brx ce cgg chr ckb da de dv ee el en eo et eu fi fo fur fy gsw ha haw hu '
            . 'ia ie io jgo ji jmc ka kaj kcg kk kkj kl ks ksb ku ky lb lg lij mas mgo ml mn mr nah nb nd ne nl nn nnh '
            . 'no nr ny nyn om or os pap ps rm rof rwk saq sc sd sdh seh sn so sq ss ssy st sv sw syr ta te teo tig tk '
            . 'tn tr ts ug ur uz ve vo vun wae xh xog yi',
            self::ONE_OTHER,
            self::DEFAULT_EXPRESSION,
        ],
        ['ca es gl it lld pt-pt scn vec', self::ONE_OTHER, self::DEFAULT_EXPRESSION],
        ['fr pt', self::ONE_MANY_OTHER, 'n < 2 ? 0 : n%1000000==0 ? 1 : 2'],
        ['ca es gl it lld pt-pt scn vec', self::ONE_MANY_OTHER, 'n==1 ? 0 : n!=0 && n%1000000==0 ? 1 : 2'],
        ['be ru uk', self::ONE_FEW_MANY, 'n%10==1 && n%100!=11 ? 0 : ' . self::ENDS_IN_2_TO_4 . ' ? 1 : 2'],
        ['bs hr sh sr', self::ONE_FEW_OTHER, 'n%10==1 && n%100!=11 ? 0 : ' . self::ENDS_IN_2_TO_4 . ' ? 1 : 2'],
        ['pl', self::ONE_FEW_MANY, 'n==1 ? 0 : ' . self::ENDS_IN_2_TO_4 . ' ? 1 : 2'],
        ['cs sk', self::ONE_FEW_OTHER, 'n==1 ? 0 : n>=2 && n<=4 ? 1 : 2'],
        ['mo ro', self::ONE_FEW_OTHER, 'n==1 ? 0 : n==0 || (n%100>0 && n%100<20) ? 1 : 2'],
        [
            'ar ars',
            self::ALL,
            'n==0 ? 0 : n==1 ? 1 : n==2 ? 2 : n%100>=3 && n%100<=10 ? 3 : n%100>=11 ? 4 : 5',
        ],
        [
            'he iu iw naq sat se sma smi smj smn sms',
            'one two other',
            'n==1 ? 0 : n==2 ? 1 : 2',
        ],
        [
            'dsb hsb sl',
            self::ONE_TWO_FEW_OTHER,
            'n%100==1 ? 0 : n%100==2 ? 1 : n%100==3 || n%100==4 ? 2 : 3',
        ],
        ['lv prg', self::ZERO_ONE_OTHER, 'n%10==0 || (n%100>=11 && n%100<=19) ? 0 : n%10==1 ? 1 : 2'],
        [
            'lt',
            self::ONE_FEW_OTHER,
            'n%10==1 && n%100!=11 ? 0 : n%10>=2 && (n%100<10 || n%100>=20) ? 1 : 2',
        ],
        [
            'ga',
            self::ONE_TWO_FEW_MANY_OTHER,
            'n==1 ? 0 : n==2 ? 1 : n>=3 && n<=6 ? 2 : n>=7 && n<=10 ? 3 : 4',
        ],
        ['cy', self::ALL, 'n==0 ? 0 : n==1 ? 1 : n==2 ? 2 : n==3 ? 3 : n==6 ? 4 : 5'],
        [
            'mt',
            self::ONE_TWO_FEW_MANY_OTHER,
            'n==1 ? 0 : n==2 ? 1 : n==0 || (n%100>=3 && n%100<=10) ? 2 : n%100>=11 && n%100<=19 ? 3 : 4',
        ],
        ['is mk', self::ONE_OTHER, 'n%10!=1 || n%100==11'],
        ['ceb fil tl', self::ONE_OTHER, 'n>3 && (n%10==4 || n%10==6 || n%10==9)'],
        ['blo cv ksh lag', self::ZERO_ONE_OTHER, 'n==0 ? 0 : n==1 ? 1 : 2'],
        ['gd', self::ONE_TWO_FEW_OTHER, 'n==1 || n==11 ? 0 : n==2 || n==12 ? 1 : n>2 && n<20 ? 2 : 3'],
        [
            'br',
            self::ONE_TWO_FEW_MANY_OTHER,
            'n%10==1 && n%100!=11 && n%100!=71 && n%100!=91 ? 0 '
            . ': n%10==2 && n%100!=12 && n%100!=72 && n%100!=92 ? 1 '
            . ': (n%10==3 || n%10==4 || n%10==9) && (n%100<10 || n%100>19) && (n%100<70 || n%100>79) && n%100<90 ? 2 '
            . ': n!=0 && n%1000000==0 ? 3 : 4',
        ],
        ['gv', self::ONE_TWO_FEW_OTHER, 'n%10==1 ? 0 : n%10==2 ? 1 : n%20==0 ? 2 : 3'],
        [
            'kw',
            self::ALL,
            'n==0 ? 0 : n==1 ? 1 : n%20==2 '
            . '|| (n%1000==0 && ((n%100000>=1000 && n%100000<=20000) '
            . '|| n%100000==40000 || n%100000==60000 || n%100000==80000)) '
            . '|| n%1000000==100000 ? 2 : n%20==3 ? 3 : n%20==1 ? 4 : 5',
        ],
        [
            'sgs',
            self::ONE_TWO_FEW_OTHER,
            'n%10==1 && n%100!=11 ? 0 : n==2 ? 1 : n%10>=2 && (n%100<10 || n%100>=20) ? 2 : 3',
        ],
        ['shi', self::ONE_FEW_OTHER, 'n<2 ? 0 : n<11 ? 1 : 2'],
        ['tzm', self::ONE_OTHER, 'n>1 && (n<11 || n>99)'],
    ];

    /**
     * @param non-empty-list<non-empty-string> $categories CLDR category of each form index.
     * @param non-empty-string $expression
     * @param bool $known False when the language is not in the table.
     */
    private function __construct(
        public array $categories,
        private string $expression,
        public bool $known = true,
    ) {
    }

    /**
     * @param string $locale Locale of the bag, in any usual form.
     * @param list<string> $used Categories holding a form in the bag.
     */
    public static function forLocale(string $locale, array $used = []): self
    {
        $tag = strtolower(str_replace('_', '-', $locale));

        return self::find($tag, $used)
            ?? self::find(explode('-', $tag)[0], $used)
            ?? new self([PluralCategory::ONE->value, PluralCategory::OTHER->value], self::DEFAULT_EXPRESSION, false);
    }

    /**
     * Value of the `Plural-Forms` header.
     */
    public function header(): string
    {
        return sprintf('nplurals=%d; plural=(%s);', count($this->categories), $this->expression);
    }

    /**
     * Whether a header states the same rule, spacing and parentheses aside.
     */
    public function matches(string $header): bool
    {
        return self::compact($header) === self::compact($this->header());
    }

    /**
     * @param list<string> $used
     */
    private static function find(string $tag, array $used): ?self
    {
        $found = null;
        foreach (self::RULES as [$languages, $categories, $expression]) {
            if (!in_array($tag, explode(' ', $languages), true)) {
                continue;
            }

            /** @var non-empty-list<non-empty-string> $list */
            $list = explode(' ', $categories);
            $found = new self($list, $expression);
            if (!in_array(PluralCategory::MANY->value, $used, true)) {
                break;
            }
        }

        return $found;
    }

    private static function compact(string $header): string
    {
        return str_replace([' ', "\t", '(', ')', ';'], '', $header);
    }
}
