<?php
namespace Mortise\Runtime;

/** Structured data: what a helper takes, checked, and what a hand-written entry holds. */
final class Schema
{
    private const CURRENCIES = 'AED AFN ALL AMD AOA ARS AUD AWG AZN BAM BBD BDT BHD BIF BMD BND BOB BRL BSD BTN BWP BYN BZD CAD CDF CHF CLP CNY COP CRC CUP CVE CZK DJF DKK DOP DZD EGP ERN ETB EUR FJD FKP GBP GEL GHS GIP GMD GNF GTQ GYD HKD HNL HTG HUF IDR ILS INR IQD IRR ISK JMD JOD JPY KES KGS KHR KMF KPW KRW KWD KYD KZT LAK LBP LKR LRD LSL LYD MAD MDL MGA MKD MMK MNT MOP MRU MUR MVR MWK MXN MYR MZN NAD NGN NIO NOK NPR NZD OMR PAB PEN PGK PHP PKR PLN PYG QAR RON RSD RUB RWF SAR SBD SCR SDG SEK SGD SHP SLE SOS SRD SSP STN SVC SYP SZL THB TJS TMT TND TOP TRY TTD TWD TZS UAH UGX USD UYU UZS VED VES VND VUV WST XAF XCD XCG XOF XPF YER ZAR ZMW ZWG';

    private const AVAILABILITY = ['InStock', 'OutOfStock', 'PreOrder', 'BackOrder', 'PreSale', 'SoldOut', 'Discontinued', 'InStoreOnly', 'OnlineOnly', 'LimitedAvailability', 'MadeToOrder', 'Reserved'];

    /** @return array{author: string, datePublished: string, dateModified?: string} */
    public static function article(mixed $author, mixed $published, mixed $modified): array
    {
        return ['author' => self::text($author, 'article() author'), 'datePublished' => self::date($published, 'article() published')]
            + ($modified === null ? [] : ['dateModified' => self::date($modified, 'article() modified')]);
    }

    /** @return array{name?: string, brand?: array, offers: array} */
    public static function product(mixed $price, mixed $currency, mixed $name, mixed $availability, mixed $brand): array
    {
        $offer = ['@type' => 'Offer', 'price' => self::price($price), 'priceCurrency' => self::oneOf($currency, explode(' ', self::CURRENCIES), "product() currency must be a code such as 'EUR' or 'USD'")];
        if ($availability !== null) {
            $offer['availability'] = 'https://schema.org/' . self::oneOf($availability, self::AVAILABILITY, 'product() availability is one of ' . implode(', ', self::AVAILABILITY));
        }

        return ($name === null ? [] : ['name' => self::text($name, 'product() name')])
            + ($brand === null ? [] : ['brand' => ['@type' => 'Brand', 'name' => self::text($brand, 'product() brand')]])
            + ['offers' => $offer];
    }

    /** @return array<string, string> answer by question */
    public static function faq(mixed $entries): array
    {
        if (!is_array($entries) || array_is_list($entries)) {
            throw new BadFact("faq() takes ['question' => 'answer'], at least one");
        }
        $found = [];
        foreach ($entries as $question => $answer) {
            // shortcut: a text without a question gets a small number as its key; a year stays a question.
            if (is_int($question) && $question < 1000) {
                throw new BadFact("faq() takes ['question' => 'answer'], and one entry has no question");
            }
            $found[self::text((string) $question, 'a faq() question')] = self::text($answer, 'a faq() answer');
        }

        return $found;
    }

    /** @return array{string, array} the type and what is known about the place */
    public static function business(mixed $street, mixed $city, mixed $postalCode, mixed $country, mixed $phone, mixed $hours, mixed $type): array
    {
        $data = ['address' => [
            '@type' => 'PostalAddress',
            'streetAddress' => self::text($street, 'localBusiness() street'),
            'addressLocality' => self::text($city, 'localBusiness() city'),
        ]];
        if ($postalCode !== null) {
            $data['address']['postalCode'] = self::text($postalCode, 'localBusiness() postalCode');
        }
        if ($country !== null) {
            $data['address']['addressCountry'] = self::text($country, 'localBusiness() country');
        }
        if ($phone !== null) {
            $data['telephone'] = self::text($phone, 'localBusiness() phone');
        }
        if ($hours !== null) {
            $data['openingHours'] = self::hours($hours);
        }
        // The other blocks have these, and one would replace the other.
        if (!is_string($type) || !preg_match('/^[A-Z][A-Za-z]+$/D', $type) || in_array($type, ['WebSite', 'Article', 'Product', 'FAQPage', 'BreadcrumbList'], true)) {
            throw new BadFact("localBusiness() type is a schema.org name such as 'Bakery' or 'Restaurant'");
        }

        return [$type, $data];
    }

    private static function text(mixed $value, string $what): string
    {
        // A number is refused too: 01234 without quotes is another number in PHP.
        if (!is_string($value) || trim($value) === '') {
            throw new BadFact("$what must be text that is not empty, in quotes");
        }

        return trim($value);
    }

    private static function date(mixed $value, string $what): string
    {
        $pattern = '/^(\d{4})-(\d\d)-(\d\d)(T([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?(Z|[+-]([01]\d|2[0-3]):[0-5]\d))?$/D';
        if (!is_string($value) || !preg_match($pattern, $value, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new BadFact("$what is a date such as '2026-03-01' or '2026-03-01T09:30+00:00'");
        }

        return $value;
    }

    private static function price(mixed $value): string
    {
        if (is_float($value)) {
            // PHP 8.5 warns when NAN is turned into text.
            // Adding zero turns -0.0 into 0.
            $value = is_finite($value) ? round($value, 4) + 0.0 : null;
        }
        $value = is_int($value) || is_float($value) ? (string) $value : $value;
        if (!is_string($value) || !preg_match('/^\d+(\.\d{1,4})?$/D', $value)) {
            throw new BadFact("product() price is a number that is not negative, such as 4.5 or '4.50'");
        }

        return $value;
    }

    private static function oneOf(mixed $value, array $allowed, string $message): string
    {
        return in_array($value, $allowed, true) ? $value : throw new BadFact($message);
    }

    /** A text stays a text and a list a list. */
    private static function hours(mixed $hours): string|array
    {
        $day = '(Mo|Tu|We|Th|Fr|Sa|Su)';
        $time = '(([01]\d|2[0-3]):[0-5]\d|24:00)';
        $list = is_array($hours) && array_is_list($hours) ? $hours : [$hours];
        foreach ($list ?: [null] as $entry) {
            if (!is_string($entry) || !preg_match("/^$day([-,]$day)* $time-$time$/D", $entry)) {
                throw new BadFact("localBusiness() hours look like 'Mo-Fr 07:00-16:00', or a list of those");
            }
        }

        return $hours;
    }

    /** @return list<array> the entry itself, or a list's entries, plus what is in "@graph" */
    public static function nodes(array $data): array
    {
        $nodes = [];
        foreach (array_is_list($data) ? $data : [$data] as $node) {
            if (!is_array($node)) {
                continue;
            }
            $nodes[] = $node;
            if (is_array($node['@graph'] ?? null)) {
                array_push($nodes, ...self::nodes($node['@graph']));
            }
        }

        return $nodes;
    }

    /** @return list<array{string, string}> name and path of each step */
    public static function trail(mixed $trail): array
    {
        $steps = [];
        foreach (is_array($trail) && !array_is_list($trail) ? $trail : [] as $name => $path) {
            // PHP turns the key "2024" into an int.
            $name = trim((string) $name);
            if ($name === '' || !is_string($path) || !preg_match('~^/(?![/\\\\])[^?#]*$~', $path)) {
                $steps = [];
                break;
            }
            $steps[] = [$name, $path];
        }

        return $steps ?: throw new BadFact("breadcrumbs() takes [name => path], such as ['Home' => '/', 'Blog' => '/blog']");
    }
}
