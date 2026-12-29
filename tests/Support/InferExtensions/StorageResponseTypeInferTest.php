<?php

use Dedoc\Scramble\Support\InferExtensions\StorageResponseTypeInfer;
use Dedoc\Scramble\Support\Type\StringType;

it('infers temporary filesystem URLs as URI strings', function () {
    $type = analyzeFile(<<<'PHP'
<?php
function downloadUrl(\Illuminate\Contracts\Filesystem\Filesystem $disk) {
    return $disk->temporaryUrl('export.xlsx', new DateTimeImmutable);
}
PHP, [app(StorageResponseTypeInfer::class)])->getFunctionDefinition('downloadUrl')->getReturnType();

    expect($type)->toBeInstanceOf(StringType::class)
        ->and($type->getAttribute('format'))->toBe('uri');
});
