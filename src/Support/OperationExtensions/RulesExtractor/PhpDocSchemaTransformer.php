<?php

namespace Dedoc\Scramble\Support\OperationExtensions\RulesExtractor;

use Dedoc\Scramble\PhpDoc\PhpDocTypeHelper;
use Dedoc\Scramble\Support\Generator\Types\StringType;
use Dedoc\Scramble\Support\Generator\Types\Type as Schema;
use Dedoc\Scramble\Support\Generator\TypeTransformer;
use Dedoc\Scramble\Support\Helpers\ExamplesExtractor;
use Illuminate\Support\Str;
use PHPStan\PhpDocParser\Ast\PhpDoc\DeprecatedTagValueNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\PhpDocNode;

class PhpDocSchemaTransformer
{
    public function __construct(
        private TypeTransformer $openApiTransformer,
    ) {}

    public function transform(Schema $type, PhpDocNode $docNode): Schema
    {
        $ruleDescription = $type->description;

        // Filtered enums inline the class description before the case table.
        $enumDescription = $type->getAttribute('description');
        if (is_string($enumDescription) && str_starts_with($ruleDescription, $enumDescription."\n")) {
            $ruleDescription = substr($ruleDescription, strlen($enumDescription) + 1);
        }

        if (count($varTags = $docNode->getVarTagValues())) {
            $varTag = array_values($varTags)[0];

            $type = $this->openApiTransformer
                ->transform(PhpDocTypeHelper::toType($varTag->type))
                ->mergeAttributes($type->attributes());
        }

        $description = (string) Str::of($docNode->getAttribute('summary') ?: '') // @phpstan-ignore argument.type
            ->append(' '.($docNode->getAttribute('description') ?: '')) // @phpstan-ignore binaryOp.invalid
            ->trim();

        if ($description !== '') {
            $description = $this->mergeDescriptions(
                $description,
                $ruleDescription,
                isEnumTable: $ruleDescription === $type->getAttribute('casesDescription'),
            );
        } else {
            $description = $type->description !== '' ? $type->description : $ruleDescription;
        }

        if ($examples = ExamplesExtractor::make($docNode)->extract(preferString: $type instanceof StringType)) {
            $type->examples($examples);
        }

        if ($default = ExamplesExtractor::make($docNode, '@default')->extract(preferString: $type instanceof StringType)) {
            $type->default($default[0]);
        }

        $deprecated = array_values($docNode->getTagsByName('@deprecated'))[0]->value ?? null;
        if ($deprecated instanceof DeprecatedTagValueNode) {
            $type->deprecated(true);

            if ($deprecated->description) {
                $description = $ruleDescription === ''
                    ? trim($description.' '.$deprecated->description)
                    : $this->mergeDescriptions($description, $deprecated->description);
            }
        }

        // Enum references append their case table when the description is set.
        if ($description !== $type->description) {
            $type->setDescription($description);
        }

        if ($format = array_values($docNode->getTagsByName('@format'))[0]->value->value ?? null) {
            $type->format($format);
        }

        if ($docNode->getTagsByName('@query')) {
            $type->setAttribute('isInQuery', true);
        }

        return $type;
    }

    private function mergeDescriptions(string $description, string $addition, bool $isEnumTable = false): string
    {
        $addition = trim($addition);

        if ($description === '') {
            return $addition;
        }

        if ($addition === '' || $this->containsDescription($description, $addition)) {
            return $description;
        }

        // Stoplight Elements collapses the table if it starts a separate paragraph.
        if ($isEnumTable) {
            return $description."\n".$addition;
        }

        if (str_contains($description, "\n") || str_contains($addition, "\n")) {
            return $description."\n\n".$addition;
        }

        $separator = Str::endsWith($description, ['.', '!', '?', ':', ';']) ? ' ' : '. ';

        return $description.$separator.$addition;
    }

    private function containsDescription(string $description, string $addition): bool
    {
        $offset = 0;
        while (($start = strpos($description, $addition, $offset)) !== false) {
            $offset = $start + strlen($addition);

            // A comma or period between digits is part of the number, not a word boundary.
            $startsInside = preg_match('/(?<=\w)|(?<=\d[.,])\d/Au', $description, offset: $start);
            $endsInside = preg_match('/\w|(?<=\d)[.,]\d/Au', $description, offset: $offset);

            if (! $startsInside && ! $endsInside) {
                return true;
            }
        }

        return false;
    }
}
