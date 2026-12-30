<?php

declare(strict_types=1);

namespace Djot\Test\TestCase;

use Djot\Node\Block\Caption;
use Djot\Node\Block\Paragraph;
use Djot\Node\Block\Table;
use Djot\Node\Block\TableRow;
use Djot\Node\Inline\Text;
use PHPUnit\Framework\TestCase;

/**
 * Tests for Node manipulation methods
 */
class NodeTest extends TestCase
{
    public function testRemoveChildrenKeepsIdentityOrderAndParentLinks(): void
    {
        $paragraph = new Paragraph();
        $children = [new Text('same'), new Text('same'), new Text('last')];
        foreach ($children as $child) {
            $paragraph->appendChild($child);
        }
        $other = new Paragraph();
        $foreign = new Text('same');
        $other->appendChild($foreign);
        $this->assertSame(0, $paragraph->removeChildren([]));
        $this->assertSame(1, $paragraph->removeChildren([$children[1], $children[1], $foreign]));
        $this->assertSame([$children[0], $children[2]], $paragraph->getChildren());
        $this->assertNull($children[1]->getParent());
        $this->assertSame($paragraph, $children[0]->getParent());
        $this->assertSame($paragraph, $children[2]->getParent());
        $this->assertSame($other, $foreign->getParent());
        $this->assertSame(0, $paragraph->removeChildren([$foreign]));
    }

    public function testRemoveChild(): void
    {
        $paragraph = new Paragraph();
        $text1 = new Text('First');
        $text2 = new Text('Second');
        $paragraph->appendChild($text1);
        $paragraph->appendChild($text2);

        $this->assertCount(2, $paragraph->getChildren());

        $result = $paragraph->removeChild($text1);

        $this->assertTrue($result);
        $this->assertCount(1, $paragraph->getChildren());
        $this->assertNull($text1->getParent());
        $this->assertSame($text2, $paragraph->getChildren()[0]);
    }

    public function testRemoveChildNotFound(): void
    {
        $paragraph = new Paragraph();
        $text1 = new Text('First');
        $text2 = new Text('Not a child');
        $paragraph->appendChild($text1);

        $result = $paragraph->removeChild($text2);

        $this->assertFalse($result);
        $this->assertCount(1, $paragraph->getChildren());
    }

    public function testRemoveChildAt(): void
    {
        $paragraph = new Paragraph();
        $text1 = new Text('First');
        $text2 = new Text('Second');
        $text3 = new Text('Third');
        $paragraph->appendChild($text1);
        $paragraph->appendChild($text2);
        $paragraph->appendChild($text3);

        $removed = $paragraph->removeChildAt(1);

        $this->assertSame($text2, $removed);
        $this->assertNull($text2->getParent());
        $this->assertCount(2, $paragraph->getChildren());
        $this->assertSame($text1, $paragraph->getChildren()[0]);
        $this->assertSame($text3, $paragraph->getChildren()[1]);
    }

    public function testRemoveChildAtInvalidIndex(): void
    {
        $paragraph = new Paragraph();
        $text1 = new Text('First');
        $paragraph->appendChild($text1);

        $removed = $paragraph->removeChildAt(5);

        $this->assertNull($removed);
        $this->assertCount(1, $paragraph->getChildren());
    }

    public function testRemoveChildAtEndKeepsOrderAndParentLinks(): void
    {
        $paragraph = new Paragraph();
        $first = new Text('first');
        $last = new Text('last');
        $paragraph->appendChild($first);
        $paragraph->appendChild($last);
        self::assertSame($last, $paragraph->removeChildAt(1));
        self::assertNull($last->getParent());
        self::assertSame([$first], $paragraph->getChildren());
        self::assertSame($paragraph, $first->getParent());
        self::assertSame($first, $paragraph->removeChildAt(0));
        self::assertNull($first->getParent());
        self::assertSame([], $paragraph->getChildren());
        self::assertNull($paragraph->removeChildAt(0));
        $paragraph->appendChild($last);
        self::assertSame([$last], $paragraph->getChildren());
        self::assertSame($paragraph, $last->getParent());
    }

    public function testReplaceChildNode(): void
    {
        $paragraph = new Paragraph();
        $text1 = new Text('First');
        $text2 = new Text('Second');
        $replacement = new Text('Replacement');
        $paragraph->appendChild($text1);
        $paragraph->appendChild($text2);

        $result = $paragraph->replaceChildNode($text1, $replacement);

        $this->assertTrue($result);
        $this->assertSame($paragraph, $replacement->getParent());
        $this->assertNull($text1->getParent());
        $this->assertSame($replacement, $paragraph->getChildren()[0]);
        $this->assertSame($text2, $paragraph->getChildren()[1]);
    }

    public function testReplaceChildNodeNotFound(): void
    {
        $paragraph = new Paragraph();
        $text1 = new Text('First');
        $notChild = new Text('Not a child');
        $replacement = new Text('Replacement');
        $paragraph->appendChild($text1);

        $result = $paragraph->replaceChildNode($notChild, $replacement);

        $this->assertFalse($result);
        $this->assertCount(1, $paragraph->getChildren());
        $this->assertSame($text1, $paragraph->getChildren()[0]);
    }

    public function testReplaceChildWithMany(): void
    {
        $paragraph = new Paragraph();
        $text1 = new Text('First');
        $text2 = new Text('Second');
        $paragraph->appendChild($text1);
        $paragraph->appendChild($text2);

        $replacements = [
            new Text('A'),
            new Text('B'),
            new Text('C'),
        ];

        $result = $paragraph->replaceChildWithMany($text1, $replacements);

        $this->assertTrue($result);
        $this->assertCount(4, $paragraph->getChildren());
        $this->assertNull($text1->getParent());

        $children = $paragraph->getChildren();
        $this->assertEquals('A', $children[0]->getContent());
        $this->assertEquals('B', $children[1]->getContent());
        $this->assertEquals('C', $children[2]->getContent());
        $this->assertSame($text2, $children[3]);

        // Check parents are set
        foreach ($replacements as $r) {
            $this->assertSame($paragraph, $r->getParent());
        }
    }

    public function testReplaceChildWithManyNotFound(): void
    {
        $paragraph = new Paragraph();
        $text1 = new Text('First');
        $notChild = new Text('Not a child');
        $paragraph->appendChild($text1);

        $result = $paragraph->replaceChildWithMany($notChild, [new Text('A')]);

        $this->assertFalse($result);
        $this->assertCount(1, $paragraph->getChildren());
    }

    public function testTableCaptionIsANestedNodeAndIsCloned(): void
    {
        $table = new Table();
        $table->appendChild(new TableRow());
        $caption = new Caption();
        $table->setCaption($caption);

        $this->assertSame([$caption, $table->getChildren()[0]], $table->getNestedNodes());
        $this->assertCount(1, $table->getChildren());

        $this->assertNotSame($caption, (clone $table)->getCaption());

        $table->removeCaption();
        $this->assertSame($table->getChildren(), $table->getNestedNodes());
    }

    public function testTableIsTheParentOfItsCaption(): void
    {
        $table = new Table();
        $caption = new Caption();
        $table->setCaption($caption);
        $this->assertSame($table, $caption->getParent());

        $clone = clone $table;
        $this->assertSame($clone, $clone->getCaption()?->getParent());

        $table->removeCaption();
        $this->assertNull($caption->getParent());
    }
}
