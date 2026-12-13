<?php

namespace Dedoc\Scramble\Tests\Infer\Reflector\Files\First;

class Twin
{
    public $target = Target::class;

    public function make()
    {
        return new Target;
    }
}
