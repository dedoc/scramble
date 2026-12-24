<?php

namespace Dedoc\Scramble\Tests\Support\OperationExtensions\RulesExtractor;

use Dedoc\Scramble\Contracts\RuleTransformer;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\Types\Type;
use Dedoc\Scramble\Support\RuleTransforming\NormalizedRule;
use Dedoc\Scramble\Support\RuleTransforming\RuleTransformerContext;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;

it('extracts form request parameters from class', function () {
    $openApi = $this->generateForRoute(function () {
        return Route::post('/test', ControllerA_FormRequestRulesExtractorPestTest::class);
    });

    expect($openApi['components']['schemas']['FormRequestA_FormRequestRulesExtractorPestTest']['properties'])
        ->toHaveKey('foo');
});
class ControllerA_FormRequestRulesExtractorPestTest
{
    public function __invoke(FormRequestA_FormRequestRulesExtractorPestTest $request) {}
}
class FormRequestA_FormRequestRulesExtractorPestTest
{
    public function rules()
    {
        return [
            'foo' => 'required',
        ];
    }
}

it('extracts form request parameters for closure route class', function () {
    $openApi = generateForRoute(Route::post(
        '/test',
        fn (FormRequestA_FormRequestRulesExtractorPestTest $request) => null,
    ));

    expect($openApi['components']['schemas']['FormRequestA_FormRequestRulesExtractorPestTest']['properties'])
        ->toHaveKey('foo');
});

it('extracts parameters with route parameter bindings', function () {
    $openApi = $this->generateForRoute(function () {
        return Route::post('/test/{user}', ControllerB_FormRequestRulesExtractorPestTest::class);
    });

    expect($openApi['components']['schemas']['FormRequestB_FormRequestRulesExtractorPestTest']['properties'])
        ->toHaveKey('foo');
});
class ControllerB_FormRequestRulesExtractorPestTest
{
    public function __invoke(FormRequestB_FormRequestRulesExtractorPestTest $request, User_FormRequestRulesExtractorPestTest $user) {}
}
class FormRequestB_FormRequestRulesExtractorPestTest
{
    public function rules()
    {
        return [
            'foo' => ['required', 'integer', Rule::in([$this->user->getNumbers()])],
        ];
    }
}

it('extracts parameters with route parameter bindings in concat', function () {
    $openApi = $this->generateForRoute(function () {
        return Route::post('/test/{user}', ControllerC_FormRequestRulesExtractorPestTest::class);
    });

    expect($openApi['components']['schemas']['FormRequestC_FormRequestRulesExtractorPestTest']['properties'])
        ->toHaveKey('foo', ['type' => 'integer'])
        ->and($openApi['components']['schemas']['FormRequestC_FormRequestRulesExtractorPestTest']['required'])
        ->toContain('foo');
});
class ControllerC_FormRequestRulesExtractorPestTest
{
    public function __invoke(FormRequestC_FormRequestRulesExtractorPestTest $request, User_FormRequestRulesExtractorPestTest $user) {}
}
class FormRequestC_FormRequestRulesExtractorPestTest
{
    public function rules()
    {
        return [
            'foo' => 'required|integer|'.Rule::in([$this->user->getNumbers()]),
        ];
    }
}

class User_FormRequestRulesExtractorPestTest extends Model
{
    protected $table = 'users';

    public function getNumbers()
    {
        return range(1, $this->id);
    }
}

it('extracts form request parameters spread from a trait method', function () {
    app()->instance(ValidationRule::class, new class implements ValidationRule
    {
        public function validate(string $attribute, mixed $value, \Closure $fail): void {}
    });

    $openApi = $this->generateForRoute(function () {
        return Route::post('/test', ControllerWithSpreadRules_FormRequestRulesExtractorPestTest::class);
    });

    $schema = $openApi['components']['schemas']['FormRequestWithSpreadRules_FormRequestRulesExtractorPestTest'];

    expect($schema['properties'])->toHaveKeys(['name', 'extra']);
});

it('preserves spread trait rules when a rule dependency cannot be instantiated', function () {
    $result = generateForRoute(
        Route::post('/test', ControllerWithSpreadRules_FormRequestRulesExtractorPestTest::class),
        result: true,
    );

    $openApi = $result->spec();

    expect($openApi['components']['schemas']['FormRequestWithSpreadRules_FormRequestRulesExtractorPestTest'])->toBe([
        'type' => 'object',
        'properties' => [
            'name' => ['type' => 'string'],
            'extra' => ['type' => 'string'],
        ],
        'title' => 'FormRequestWithSpreadRules_FormRequestRulesExtractorPestTest',
    ])->and($result->diagnostics()->all())->toBeEmpty();
});

class ControllerWithSpreadRules_FormRequestRulesExtractorPestTest
{
    public function __invoke(FormRequestWithSpreadRules_FormRequestRulesExtractorPestTest $request) {}
}

class FormRequestWithSpreadRules_FormRequestRulesExtractorPestTest extends FormRequest
{
    use HasExtraRules_FormRequestRulesExtractorPestTest;

    public function rules(ValidationRule $rule): array
    {
        return [
            'name' => ['string'],
            ...$this->extraRules(),
        ];
    }
}

trait HasExtraRules_FormRequestRulesExtractorPestTest
{
    public function extraRules(): array
    {
        return [
            'extra' => ['string', app(ValidationRule::class)],
        ];
    }
}

it('preserves rule descriptions alongside form request PHPDoc', function (string $field, string $expected) {
    Scramble::configure()->withRuleTransformers(SiretRuleTransformer::class);

    $openApi = generateForRoute(Route::post('/test', fn (SiretRequest $request) => null));

    $properties = $openApi['components']['schemas']['SiretRequest']['properties'];

    expect($properties[$field])->toHaveKey('description', $expected);
})->with([
    'both descriptions' => ['repairer_siret', "Repairer's SIRET. Must be a valid SIRET (14 digits)"],
    'PHPDoc only' => ['name', "Repairer's name"],
    'rule only' => ['siret', 'Must be a valid SIRET (14 digits)'],
    'identical descriptions' => ['supplier_siret', 'Must be a valid SIRET (14 digits)'],
    'type override' => ['buyer_siret', "Buyer's SIRET. Must be a valid SIRET (14 digits)"],
    'type override without text' => ['seller_siret', 'Must be a valid SIRET (14 digits)'],
    'multiline PHPDoc' => ['partner_siret', "Partner ID\n- For companies only\n\nMust be a valid SIRET (14 digits)"],
    'rule already in PHPDoc' => ['documented_siret', 'SIRET. Must be a valid SIRET (14 digits).'],
    'deprecated field' => ['old_siret', 'Old ID. Must be a valid SIRET (14 digits). Use repairer_siret.'],
    'multiple rules' => ['registered_siret', 'Company ID. Must be registered. Must be a valid SIRET (14 digits)'],
    'partial number' => ['reference', 'Previous limit: Max 100. Max 10'],
    'decimal prefix' => ['size', 'Max 10.5 MB. Max 10'],
    'grouped number prefix' => ['limit', 'Limit is 10,000. Limit is 10'],
    'decimal suffix' => ['weight', 'Weight 2.5 kg. 5 kg'],
    'grouped number suffix' => ['quantity', 'Up to 1,500 units. 500 units'],
    'sentence punctuation' => ['count', 'Max 10. Per request.'],
    'numbered item' => ['item', '1.Max 10'],
    'later complete match' => ['total', 'Max 10.5 MB. Max 10'],
    'file size' => ['avatar', 'Avatar. Maximum file size: 100 kilobytes.'],
]);

class SiretRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            /** Repairer's SIRET */
            'repairer_siret' => ['required', 'string', 'siret'],
            /** Repairer's name */
            'name' => ['string'],
            'siret' => ['string', 'siret'],
            /** Must be a valid SIRET (14 digits) */
            'supplier_siret' => ['string', 'siret'],
            /**
             * Buyer's SIRET.
             *
             * @var string
             */
            'buyer_siret' => ['siret'],
            /** @var string */
            'seller_siret' => ['siret'],
            /**
             * Partner ID
             * - For companies only
             */
            'partner_siret' => ['string', 'siret'],
            /** SIRET. Must be a valid SIRET (14 digits). */
            'documented_siret' => ['string', 'siret'],
            /**
             * Old ID
             *
             * @deprecated Use repairer_siret.
             */
            'old_siret' => ['string', 'siret'],
            /** Company ID */
            'registered_siret' => ['string', 'describe:Must be registered.', 'siret'],
            /** Previous limit: Max 100 */
            'reference' => ['string', 'describe:Max 10'],
            /** Max 10.5 MB */
            'size' => ['describe:Max 10'],
            /** Limit is 10,000 */
            'limit' => ['describe:Limit is 10'],
            /** Weight 2.5 kg */
            'weight' => ['describe:5 kg'],
            /** Up to 1,500 units */
            'quantity' => ['describe:500 units'],
            /** Max 10. Per request. */
            'count' => ['describe:Max 10'],
            /** 1.Max 10 */
            'item' => ['describe:Max 10'],
            /** Max 10.5 MB. Max 10 */
            'total' => ['describe:Max 10'],
            /** Avatar */
            'avatar' => 'file|max:100',
        ];
    }
}

class SiretRuleTransformer implements RuleTransformer
{
    public function shouldHandle(NormalizedRule $rule): bool
    {
        return $rule->is('siret') || $rule->is('describe');
    }

    public function toSchema(Type $previous, NormalizedRule $rule, RuleTransformerContext $context): Type
    {
        $description = $rule->is('siret') ? 'Must be a valid SIRET (14 digits)' : $rule->getParameters()[0];

        return $previous->setDescription(trim($previous->description.' '.$description));
    }
}

it('overrides enum class descriptions but keeps filtered case descriptions', function ($strategy, string $expected) {
    config()->set('scramble.enum_cases_description_strategy', $strategy);

    $openApi = generateForRoute(Route::post('/test', fn (FilteredStatusRequest $request) => null));
    $properties = $openApi['components']['schemas']['FilteredStatusRequest']['properties'];

    expect($properties['included']['description'])->toBe($expected)
        ->and($properties['excluded']['description'])->toBe($expected)
        ->and($properties['overridden']['description'])->toBe($expected);
})->with([
    'no case descriptions' => [false, 'Field text'],
    'case table' => ['description', "Field text\n| |\n|---|\n| `active` <br/> Active account. |"],
])->skip(! method_exists(Enum::class, 'only'));

it('keeps the deprecation reason separate from the enum table', function () {
    config()->set('scramble.enum_cases_description_strategy', 'description');
    Scramble::configure()->withRuleTransformers(SiretRuleTransformer::class);

    $openApi = generateForRoute(Route::post('/test', fn (FilteredStatusRequest $request) => null));
    $fields = $openApi['components']['schemas']['FilteredStatusRequest']['properties'];

    expect($fields['legacy']['description'])->toBe(<<<'EOF'
Field text. Must be active. Use status.
| |
|---|
| `active` <br/> Active account. |
| `inactive` <br/>  |
EOF)
        ->and($fields['legacy_filtered']['description'])->toBe(<<<'EOF'
Field text
| |
|---|
| `active` <br/> Active account. |

Use status.
EOF);
})->skip(! method_exists(Enum::class, 'only'));

/** Enum class docs. */
enum AccountStatus: string
{
    /** Active account. */
    case ACTIVE = 'active';
    case INACTIVE = 'inactive';
}

class FilteredStatusRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            /** Field text */
            'included' => [Rule::enum(AccountStatus::class)->only([AccountStatus::ACTIVE])],
            /** Field text */
            'excluded' => [Rule::enum(AccountStatus::class)->except([AccountStatus::INACTIVE])],
            /**
             * Field text
             *
             * @var AccountStatus
             */
            'overridden' => [Rule::enum(AccountStatus::class)->only([AccountStatus::ACTIVE])],
            /**
             * Field text
             *
             * @var AccountStatus
             *
             * @deprecated Use status.
             */
            'legacy' => ['describe:Must be active'],
            /**
             * Field text
             *
             * @var AccountStatus
             *
             * @deprecated Use status.
             */
            'legacy_filtered' => [Rule::enum(AccountStatus::class)->except([AccountStatus::INACTIVE])],
        ];
    }
}
