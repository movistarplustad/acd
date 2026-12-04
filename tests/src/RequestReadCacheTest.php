<?php
namespace Acd;

use Acd\Model\ContentDo;
use Acd\Model\ContentLoader;
use Acd\Model\Mongodb\RequestReadCache;
use Acd\Model\StructureDo;
use Acd\Tests\MongoTestCase;
use MongoDB\BSON\ObjectId;

class RequestReadCacheTest extends MongoTestCase
{
	private const STRUCTURE = 'chat_tienda';

	protected function tearDown(): void
	{
		RequestReadCache::end();
	}

	private function loader(): ContentLoader
	{
		$loader = new ContentLoader();
		$loader->setId(self::STRUCTURE);
		return $loader;
	}

	private function saveContent(string $title): ContentDo
	{
		$structure = new StructureDo();
		$structure->setId(self::STRUCTURE);
		$structure->loadFromFile();

		$content = new ContentDo();
		$content->buildSkeleton($structure);
		$content->setTitle($title);
		return $this->loader()->saveContent($content);
	}

	private function renameInDatabase(string $id, string $title): void
	{
		$this->db->content->updateOne(['_id' => new ObjectId($id)], ['$set' => ['title' => $title]]);
	}

	public function testDisabledByDefaultAlwaysCallsTheLoader()
	{
		$calls = 0;
		$loader = function () use (&$calls) {
			$calls++;
			return ['n' => $calls];
		};

		$this->assertFalse(RequestReadCache::isEnabled());
		$this->assertSame(['n' => 1], RequestReadCache::remember('conn', 'content', 'a', [], $loader));
		$this->assertSame(['n' => 2], RequestReadCache::remember('conn', 'content', 'a', [], $loader));
	}

	public function testRemembersDocumentsByConnectionCollectionIdAndOptions()
	{
		RequestReadCache::begin();
		$calls = 0;
		$loader = function () use (&$calls) {
			$calls++;
			return ['n' => $calls];
		};

		$this->assertSame(['n' => 1], RequestReadCache::remember('conn', 'content', 'a', [], $loader));
		$this->assertSame(['n' => 1], RequestReadCache::remember('conn', 'content', 'a', [], $loader));
		$this->assertSame(['n' => 2], RequestReadCache::remember('conn', 'content', 'b', [], $loader));
		$this->assertSame(['n' => 3], RequestReadCache::remember('conn', 'structure', 'a', [], $loader));
		$this->assertSame(['n' => 4], RequestReadCache::remember('other', 'content', 'a', [], $loader));
		$this->assertSame(['n' => 5], RequestReadCache::remember('conn', 'content', 'a', ['typeMap' => []], $loader));
	}

	public function testMissingDocumentsAreNotRemembered()
	{
		RequestReadCache::begin();
		$results = [null, ['found' => true]];
		$loader = function () use (&$results) {
			return array_shift($results);
		};

		$this->assertNull(RequestReadCache::remember('conn', 'content', 'a', [], $loader));
		$this->assertSame(['found' => true], RequestReadCache::remember('conn', 'content', 'a', [], $loader));
	}

	public function testEntryLimitStopsRememberingNewDocuments()
	{
		RequestReadCache::begin(true, 1);
		$calls = 0;
		$loader = function () use (&$calls) {
			$calls++;
			return ['n' => $calls];
		};

		RequestReadCache::remember('conn', 'content', 'a', [], $loader);
		RequestReadCache::remember('conn', 'content', 'b', [], $loader);

		$this->assertSame(['n' => 1], RequestReadCache::remember('conn', 'content', 'a', [], $loader));
		$this->assertSame(['n' => 3], RequestReadCache::remember('conn', 'content', 'b', [], $loader));
	}

	public function testContentIsReadOncePerRequestWhenEnabled()
	{
		$id = $this->saveContent('Título original')->getId();

		RequestReadCache::begin();
		$this->assertSame('Título original', $this->loader()->loadContent('id', $id)->getTitle());
		$this->renameInDatabase($id, 'Título cambiado por fuera');
		$this->assertSame('Título original', $this->loader()->loadContent('id', $id)->getTitle());

		RequestReadCache::end();
		$this->assertSame('Título cambiado por fuera', $this->loader()->loadContent('id', $id)->getTitle());
	}

	public function testSavingDisablesTheCacheForTheRestOfTheRequest()
	{
		$id = $this->saveContent('Título original')->getId();

		RequestReadCache::begin();
		$content = $this->loader()->loadContent('id', $id);
		$content->setTitle('Título guardado');
		$this->loader()->saveContent($content);

		$this->assertFalse(RequestReadCache::isEnabled());
		$this->assertSame('Título guardado', $this->loader()->loadContent('id', $id)->getTitle());
	}

	public function testMissingContentIsStillNullWithTheCacheEnabled()
	{
		RequestReadCache::begin();

		$this->assertNull($this->loader()->loadContent('id', '000000000000000000000000'));
	}
}
