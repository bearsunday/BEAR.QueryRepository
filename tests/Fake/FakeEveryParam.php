<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\Resource\Annotation\ResourceParam;
use BEAR\Resource\ResourceObject;
use FakeVendor\HelloWorld\Input\IdInput;
use Koriym\FileUpload\ErrorFileUpload;
use Koriym\FileUpload\FileUpload;
use Ray\InputQuery\Attribute\Input;
use Ray\InputQuery\Attribute\InputFile;
use Ray\WebContextParam\Annotation\CookieParam;

/** An onGet() with a parameter of each kind BEAR.Resource reads, value parameters among the others */
final class FakeEveryParam extends ResourceObject
{
    #[ResourceParam(uri: 'app://self/user?id=1#name', param: 'owner')]
    public function onGet(
        string $userId,
        FakeColor $color,
        #[Input] IdInput $input,
        string $owner,
        #[ResourceParam(uri: 'app://self/user?id=1#name')] string $nickname,
        #[CookieParam('tok')] string $tok,
        #[Input] string $name,
        #[Input] FakeFilterInput $filter,
        #[InputFile] array $files,
        #[InputFile] FileUpload|ErrorFileUpload $file,
        int $perPage = 10,
    ): static {
        return $this;
    }
}
