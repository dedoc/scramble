<?php

namespace Dedoc\Scramble\Tests\Infer\Reflector\Files\Second;

class Twin
{
    public $target = Target::class;

    public function make()
    {
        return new Target;
    }
}
