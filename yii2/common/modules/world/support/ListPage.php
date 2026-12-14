<?php
namespace common\modules\world\support;

/** Fixed-size world lists preserve the requested page even when it is empty. */
final readonly class ListPage
{
    public const SIZE = 20;

    public function __construct(private int $number) {}

    public function offset(): int
    {
        return ($this->number - 1) * self::SIZE;
    }

    public function metadata(int $total): array
    {
        return [
            'totalCount' => $total,
            'pageCount' => (int)ceil($total / self::SIZE),
            'currentPage' => $this->number,
            'perPage' => self::SIZE,
        ];
    }
}
