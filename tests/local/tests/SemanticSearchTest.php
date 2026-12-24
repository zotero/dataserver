<?php

/**
 * Database tests for search indexing progress, cleanup requests, and validation of cached hits.
 * Uses controlled queue responses to guard completed-range acknowledgements and current-source
 * checks without requiring Elasticsearch or cloud services.
 */

require_once 'include/bootstrap.inc.php';
require_once __DIR__ . '/../../../model/Error.inc.php';

class ReadySemanticSearch extends Zotero_SemanticSearch {
	protected static function http($body) {
		if (isset($body['readyModel'])) return $body;
		return parent::http($body);
	}
}

class SemanticSearchTest extends \PHPUnit\Framework\TestCase {
	private $aws, $libraryID, $userID, $shard, $items = [], $storageFiles = [], $original = [], $originalModels, $originalOffer;
	public function setUp(): void {
		require 'include/config.inc.php';
		$this->aws = Z_Core::$AWS;
		setTestAWSSDK($this->mockQueue(function () {}));
		$this->shard = Zotero_Shards::getByLibraryID(Zotero_Users::getLibraryIDFromUserID($config['userID']));
		foreach (['SEMANTIC_SEARCH_RETENTION_SECONDS','EMBEDDING_LIVE_QUEUE_URL','EMBEDDING_BACKFILL_QUEUE_URL',
				'SEMANTIC_INDEXING_QUEUE_URL','EMBEDDING_DESKTOP_UPGRADE_TARGET'] as $name) $this->original[$name] = Z_CONFIG::$$name;
		Z_CONFIG::$EMBEDDING_DESKTOP_UPGRADE_TARGET = null;
		setTestGenerationQueues();
		Z_CONFIG::$SEMANTIC_INDEXING_QUEUE_URL = '';
		$this->originalOffer = Zotero_LibraryEmbeddingModels::$upgradeOfferForLibrary;
		Zotero_LibraryEmbeddingModels::$upgradeOfferForLibrary = null;
		$this->originalModels = Z_CONFIG::$EMBEDDING_MODELS;
		Z_CONFIG::$EMBEDDING_MODELS = [1 => ['modelId' => 'test/fixture', 'revision' => str_repeat('0',40), 'dimensions' => 3], 2 => ['modelId' => 'test/fixture', 'revision' => str_repeat('0',40), 'dimensions' => 3]];

		Z_CONFIG::$EMBEDDING_MODELS[2]['advertised'] = false;
		$this->libraryID = Zotero_Libraries::add('user', $this->shard); $this->userID = 1000000000 + $this->libraryID;
		Zotero_DB::query('INSERT INTO users (userID,libraryID,username) VALUES (?,?,?)', [$this->userID, $this->libraryID, 'search-test-' . $this->libraryID]);
		Zotero_DB::query('UPDATE shardLibraries SET version=10 WHERE libraryID=?',$this->libraryID,$this->shard);
		foreach ([1,2] as $model) Zotero_DB::query('INSERT INTO libraryEmbeddingModels (libraryID,modelVersion,clientLastDemand) VALUES (?,?,NOW())',[$this->libraryID,$model], $this->shard);
		$candidates = [];
		foreach (['ABCD2345','WXYZ2345'] as $key) {
			$id = Zotero_ID::get('items'); $this->items[] = $id;
			Zotero_DB::query("INSERT INTO items (itemID,libraryID,itemTypeID,`key`,version,dateAdded,dateModified,serverDateModified) VALUES (?,?,2,?,10,NOW(),NOW(),NOW())", [$id, $this->libraryID, $key], $this->shard);
			Zotero_DB::query('INSERT INTO itemData (itemID,fieldID,value,itemDataValueHash) VALUES (?,110,?,MD5(?))', [$id, 'Solar storage ' . $key, 'Solar storage ' . $key], $this->shard);
			$candidates[] = (object) ['itemKey' => $key,'itemVersion' => 10,'inputHash'=>hash('sha256','fixture text'),'vector' => [1,0,0]];
		}
		Zotero_ItemEmbeddings::importItems($this->libraryID, 1, $candidates);
	}
	public function tearDown(): void {
		if ($this->libraryID === null) return;
		Zotero_DB::rollback(true);
		Z_CONFIG::$SEMANTIC_INDEXING_QUEUE_URL='';
		Zotero_SemanticSearch::flushRefreshes();
		Zotero_LibraryEmbeddingModels::$upgradeOfferForLibrary = $this->originalOffer;
		setTestAWSSDK($this->aws);
		foreach ($this->original as $name => $value) Z_CONFIG::$$name = $value;
		Z_CONFIG::$EMBEDDING_MODELS = $this->originalModels;
		foreach ($this->items as $id) Zotero_Items::unload($id);
		Zotero_DB::query('DELETE FROM users WHERE userID=?', $this->userID);
		Zotero_DB::query('DELETE FROM settings WHERE libraryID=?', $this->libraryID, $this->shard);
		Zotero_DB::query('DELETE FROM shardLibraries WHERE libraryID=?', $this->libraryID, $this->shard);
		Zotero_DB::query('DELETE FROM libraries WHERE libraryID=?', $this->libraryID);
		foreach ($this->storageFiles as $id) Zotero_DB::query('DELETE FROM storageFiles WHERE storageFileID=?', $id);
	}
	private function page($options=[]) { return Zotero_SemanticSearch::indexing($this->libraryID,(object)array_merge(['modelVersion'=>1,'limit'=>1,'maxResponseBytes'=>4194304],$options)); }
	private function offer($version) {
		Z_CONFIG::$EMBEDDING_MODELS[$version]['advertised'] = true;
		Zotero_LibraryEmbeddingModels::$upgradeOfferForLibrary = fn($libraryID) => $libraryID === $this->libraryID ? $version : null;
	}
	private function enroll() {
		return ReadySemanticSearch::recordSearch($this->libraryID)['modelVersion'];
	}
	private function hit($item) {
		return ['libraryID'=>$this->libraryID] + array_intersect_key($item, array_flip(['kind','modelVersion','itemKey','publicationVersion']));
	}

	private function addLateUpload($models) {
		$library = $this->libraryID;
		// An old attachment becomes eligible when its file arrives, without an item-version change.
		$id = Zotero_ID::get('items');
		$this->items[] = $id;
		Zotero_DB::query("INSERT INTO items (itemID,libraryID,itemTypeID,`key`,version,dateAdded,dateModified,serverDateModified)
			VALUES (?,?,14,'FILE2345',5,NOW(),NOW(),NOW())", [$id,$library], $this->shard);
		Zotero_DB::query("INSERT INTO itemAttachments (itemID,linkMode,mimeType,path) VALUES (?,'IMPORTED_FILE','application/pdf','storage:coverage.pdf')", $id, $this->shard);
		$hash = md5("coverage $library");
		Zotero_DB::query("INSERT INTO storageFiles (hash,filename,size,zip) VALUES (?,'coverage.pdf',1,0)", $hash);
		$file = Zotero_DB::valueQuery('SELECT storageFileID FROM storageFiles WHERE hash=?',$hash);
		$this->storageFiles[] = $file;
		Zotero_DB::query('INSERT INTO storageFileItems (storageFileID,itemID,mtime,size) VALUES (?,?,0,1)',[$file,$id],$this->shard);
		Zotero_DB::query('UPDATE shardLibraries SET version=11 WHERE libraryID=?',$library,$this->shard);
		foreach ($models as $model) {
			Zotero_DB::query('INSERT INTO itemAttachmentEmbeddings (itemID,libraryID,modelVersion) VALUES (?,?,?)',[$id,$library,$model],$this->shard);
		}
		return [$id,$hash];
	}

	private function discoveryPage($model, $since, $upper = null) {
		return Zotero_ItemEmbeddings::getItemsToProcess($this->libraryID,$model,(object)[
			'sinceVersion'=>$since,'upperVersion'=>$upper,'maxItems'=>100,'scanLimit'=>100,'regularItems'=>true,'maxResponseBytes'=>4194304]);
	}

	private function finishPass($model, $since = 0, $candidates = [], $cache = null) {
		$page = $this->discoveryPage($model,$since);
		$this->assertNull($page['nextCursor']);
		$coverage = (object)['sinceVersion'=>$page['sinceVersion'],
			'upperVersion'=>$page['upperVersion'],'itemIDs'=>array_column(array_column($page['items'],'position'),1),'final'=>true];
		if ($cache !== null) $coverage->indexCacheID = $cache;
		Zotero_ItemEmbeddings::importItems($this->libraryID,$model,$candidates,$coverage,$confirmed);
		return $confirmed;
	}

	private function mockQueue(callable $onSend) {
		return new \Aws\Sdk(['region' => 'us-east-1', 'version' => 'latest',
			'credentials' => ['key' => 'test', 'secret' => 'test'],
			'handler' => function ($command) use ($onSend) {
				$onSend($command);
				return \GuzzleHttp\Promise\Create::promiseFor(new \Aws\Result(['MessageId' => 'refresh']));
			}]);
	}

	public function testCollectionScopeUsesCurrentMembershipAndIncludesChildAttachments() {
		$this->enroll();
		$hits = array_map(fn($item) => $this->hit($item), $this->page(['limit'=>25])['items']);
		$collections = [];
		foreach (['CLLN2345','CHLD2345'] as $key) {
			Zotero_DB::query('INSERT INTO collections (libraryID,collectionName,`key`,version) VALUES (?,?,?,10)',
				[$this->libraryID, $key, $key], $this->shard);
			$collections[] = (int) Zotero_DB::valueQuery('SELECT collectionID FROM collections WHERE libraryID=? AND `key`=?', [$this->libraryID, $key], $this->shard);
		}
		Zotero_DB::query('UPDATE collections SET parentCollectionID=? WHERE collectionID=?', $collections, $this->shard);
		foreach ($collections as $i => $id) Zotero_DB::query('INSERT INTO collectionItems (collectionID,itemID) VALUES (?,?)', [$id, $this->items[$i]], $this->shard);
		$sourceHash = md5('collection fixture ' . $this->libraryID);
		Zotero_DB::query("INSERT INTO storageFiles (hash,filename,size,zip) VALUES (?,'scope.pdf',1,0)", $sourceHash);
		$fileID = Zotero_DB::valueQuery("SELECT storageFileID FROM storageFiles WHERE hash=? AND filename='scope.pdf' AND zip=0", $sourceHash);
		$this->storageFiles[] = $fileID;
		foreach (['ATCH2345','SLNF2345'] as $i => $key) {
			$id = Zotero_ID::get('items'); $this->items[] = $id;
			Zotero_DB::query("INSERT INTO items (itemID,libraryID,itemTypeID,`key`,version,dateAdded,dateModified,serverDateModified) VALUES (?,?,14,?,10,NOW(),NOW(),NOW())", [$id, $this->libraryID, $key], $this->shard);
			Zotero_DB::query("INSERT INTO itemAttachments (itemID,sourceItemID,linkMode,mimeType,path) VALUES (?,?,'IMPORTED_FILE','application/pdf','storage:scope.pdf')", [$id, $i === 0 ? $this->items[0] : null], $this->shard);
			if ($i === 0) Zotero_Items::setTopLevelItem([$id],$this->items[0],$this->shard);
			Zotero_DB::query('INSERT INTO storageFileItems (storageFileID,itemID,mtime,size) VALUES (?,?,0,1)', [$fileID, $id], $this->shard);
			Zotero_DB::query('INSERT INTO itemAttachmentEmbeddings (itemID,libraryID,modelVersion,embeddingsVersion) VALUES (?,?,1,?)', [$id, $this->libraryID, $i + 3], $this->shard);
			$hits[] = ['libraryID'=>$this->libraryID,'modelVersion'=>1,'publicationVersion'=>$i + 3,'kind'=>'chunk','itemKey'=>$key,
				'sourceHash'=>$sourceHash,'anchor'=>['page'=>1]];
		}
		Zotero_DB::query('INSERT INTO collectionItems (collectionID,itemID) VALUES (?,?)', [$collections[0], $this->items[3]], $this->shard);
		$search = fn($keys) => array_column(Zotero_SemanticSearch::validateHits($this->libraryID, 1, $hits, $keys), 'itemKey');
		$this->assertSame(['ABCD2345','ATCH2345','SLNF2345'], $search(['CLLN2345']));
		$this->assertSame(['WXYZ2345'], $search(['CHLD2345']));
		$this->assertSame(['ABCD2345','WXYZ2345','ATCH2345','SLNF2345'], $search(['CLLN2345','CHLD2345','CLLN2345']));
		$this->assertSame([], $search([]));
		$visible = Zotero_SemanticSearch::validateHits($this->libraryID, 1, $hits);
		$this->assertCount(4, $visible);
		$this->assertSame(['itemKey'=>'ABCD2345'], $visible[0]);
		$this->assertSame(['itemKey'=>'ATCH2345','sourceHash'=>$sourceHash,'anchor'=>['page'=>1]], $visible[2]);
		$stale = array_merge($hits[2], ['sourceHash'=>md5('old attachment')]);
		$this->assertSame([], Zotero_SemanticSearch::validateHits($this->libraryID, 1, [$stale]));
		// Fresh membership excludes a reparented attachment even though its vectors are still current.
		Zotero_DB::query('UPDATE itemAttachments SET sourceItemID=? WHERE itemID=?', [$this->items[1], $this->items[2]], $this->shard);
		Zotero_Items::setTopLevelItem([$this->items[2]],$this->items[1],$this->shard);
		$this->assertSame(['ABCD2345','SLNF2345'], $search(['CLLN2345']));
		$this->assertSame(['WXYZ2345','ATCH2345'], $search(['CHLD2345']));
		Zotero_DB::query('DELETE FROM collectionItems WHERE collectionID=? AND itemID=?', [$collections[0], $this->items[0]], $this->shard);
		$this->assertSame(['SLNF2345'], $search(['CLLN2345']));
		// A replacement still awaiting processing cannot scope a search or return its old hit.
		Zotero_DB::query('UPDATE itemAttachmentEmbeddings SET embeddingsVersion=NULL WHERE itemID=?',$this->items[3],$this->shard);
		$this->assertSame([], $search(['CLLN2345']));
		$this->assertSame([], ReadySemanticSearch::search($this->libraryID,'solar',5,['CLLN2345'])['items']);
		Zotero_DB::query('INSERT INTO deletedItems (itemID) VALUES (?)', $this->items[1], $this->shard);
		$this->assertSame([], $search(['CHLD2345']));
		Zotero_DB::query('INSERT INTO deletedCollections (collectionID) VALUES (?)', $collections[0], $this->shard);
		$this->expectException(HTTPException::class); $this->expectExceptionCode(400);
		$search(['CLLN2345']);
	}

	public function testNotePermissionsAndAnnotationParentsUseCurrentSQL() {
		$collectionKey='CLLN2345';
		Zotero_DB::query('INSERT INTO collections (libraryID,collectionName,`key`,version) VALUES (?,?,?,10)',
			[$this->libraryID,'Notes',$collectionKey],$this->shard);
		$collectionID=Zotero_DB::valueQuery('SELECT collectionID FROM collections WHERE libraryID=? AND `key`=?',[$this->libraryID,$collectionKey],$this->shard);
		Zotero_DB::query('INSERT INTO collectionItems (collectionID,itemID) VALUES (?,?)',[$collectionID,$this->items[0]],$this->shard);
		$attachmentID=Zotero_ID::get('items'); $this->items[]=$attachmentID;
		Zotero_DB::query("INSERT INTO items (itemID,libraryID,itemTypeID,`key`,version,dateAdded,dateModified,serverDateModified) VALUES (?,?,14,'ATCH2345',10,NOW(),NOW(),NOW())",[$attachmentID,$this->libraryID],$this->shard);
		Zotero_DB::query("INSERT INTO itemAttachments (itemID,sourceItemID,linkMode,mimeType,path) VALUES (?,?,'IMPORTED_FILE','application/pdf','storage:fixture.pdf')",[$attachmentID,$this->items[0]],$this->shard);
		$hits=[];
		foreach (['note'=>'NNTE2345','annotation'=>'ANNT2345'] as $type=>$key) {
			$id=Zotero_ID::get('items'); $this->items[]=$id;
			Zotero_DB::query("INSERT INTO items (itemID,libraryID,itemTypeID,`key`,version,dateAdded,dateModified,serverDateModified) VALUES (?,?,?,?,10,NOW(),NOW(),NOW())",[$id,$this->libraryID,Zotero_ItemTypes::getID($type),$key],$this->shard);
			if ($type==='note') Zotero_DB::query("INSERT INTO itemNotes (itemID,sourceItemID,note,noteSanitized,title,hash) VALUES (?,?,'Text','','Text',MD5('Text'))",[$id,$this->items[0]],$this->shard);
			else Zotero_DB::query("INSERT INTO itemAnnotations (itemID,parentItemID,type,text,comment,color,pageLabel,sortIndex,position) VALUES (?,?,'highlight','Text','','ffff00','1','00000|000000|00000','{}')",[$id,$attachmentID],$this->shard);
			Zotero_Items::setTopLevelItem([$id],$this->items[0],$this->shard);
			$outcome=Zotero_ItemEmbeddings::importItems($this->libraryID,1,[(object)['itemKey'=>$key,'itemVersion'=>10,'inputHash'=>hash('sha256','fixture text'),'vector'=>[1,0,0]]]);
			$hits[]=['kind'=>'item','itemKey'=>$key,'libraryID'=>$this->libraryID,'modelVersion'=>1,'publicationVersion'=>$outcome];
		}
		$this->assertCount(2,Zotero_SemanticSearch::validateHits($this->libraryID,1,$hits,[$collectionKey]));
		$this->assertSame(['ANNT2345'],array_column(Zotero_SemanticSearch::validateHits($this->libraryID,1,$hits,null,false),'itemKey'));
		$this->assertSame(['ANNT2345'],array_column(Zotero_SemanticSearch::validateHits($this->libraryID,1,$hits,[$collectionKey],false),'itemKey'));
		Zotero_DB::query('INSERT INTO deletedItems (itemID) VALUES (?)',$attachmentID,$this->shard);
		$this->assertSame(['NNTE2345'],array_column(Zotero_SemanticSearch::validateHits($this->libraryID,1,$hits),'itemKey'));
		$this->assertSame(['NNTE2345'],array_column(Zotero_SemanticSearch::validateHits($this->libraryID,1,$hits,[$collectionKey]),'itemKey'));
		Zotero_DB::query('INSERT INTO deletedItems (itemID) VALUES (?)',$this->items[0],$this->shard);
		$this->assertSame([],Zotero_SemanticSearch::validateHits($this->libraryID,1,$hits));
	}

	public function testEmptyItemCompletionIsDeliveredAndCannotValidateOldSearchHits() {
		$this->enroll();
		$item=$this->page()['items'][0];
		$outcome=Zotero_ItemEmbeddings::importItems($this->libraryID,1,[(object)['itemKey'=>$item['itemKey'],'itemVersion'=>10,
			'expectedPublicationVersion'=>$item['publicationVersion'],'inputHash'=>hash('sha256',''),'vector'=>null]]);
		$this->assertIsInt($outcome);
		$items=$this->page(['limit'=>25])['items'];
		$empty=$items[count($items)-1];
		$this->assertNull($empty['vector']);
		$this->assertArrayNotHasKey('data',$empty);
		$this->assertSame([],Zotero_SemanticSearch::validateHits($this->libraryID,1,[$this->hit($empty)]));
		$this->assertSame([],Zotero_SemanticSearch::validateHits($this->libraryID,1,[$this->hit($item)]));
	}

	public function testEmptyAndInvalidCollectionScopesDoNotReachTheQueryBackend() {
		$clientLastDemandSQL = 'SELECT clientLastDemand FROM libraryEmbeddingModels WHERE libraryID=? AND modelVersion=1';
		Zotero_DB::query('UPDATE libraryEmbeddingModels SET clientLastDemand=NOW()-INTERVAL 2 HOUR WHERE libraryID=? AND modelVersion=1',
			$this->libraryID, $this->shard);
		$clientLastDemand = Zotero_DB::valueQuery($clientLastDemandSQL, $this->libraryID, $this->shard);
		foreach (['', "\u{00A0}"] as $query) {
			try {
				ReadySemanticSearch::search($this->libraryID, $query, 10);
				$this->fail('Blank query must fail before search activity');
			}
			catch (HTTPException $e) { $this->assertSame(400, $e->getCode()); }
		}
		foreach ([['MISSING2'], ['bad-key'], [123], array_fill(0, 101, 'CLLN2345')] as $keys) {
			try {
				ReadySemanticSearch::search($this->libraryID, 'storage', 10, $keys);
				$this->fail('Invalid scope must fail before query retrieval');
			}
			catch (HTTPException $e) { $this->assertSame(400, $e->getCode()); }
		}
		$this->assertFalse(Zotero_DB::valueQuery('SELECT indexLastDemand FROM libraryEmbeddingModels WHERE indexSelected=1 AND libraryID=?', $this->libraryID, $this->shard));
		$this->assertSame($clientLastDemand, Zotero_DB::valueQuery($clientLastDemandSQL, $this->libraryID, $this->shard));
		$this->assertSame(['partial'=>true,'items'=>[]], ReadySemanticSearch::search($this->libraryID, 'storage', 10, []));
	}
	public function testSearchKeepsPartialHitsUntilTheServingModelIsCoveredAndVisible() {
		$library = $this->libraryID;
		$this->enroll();
		$batch = $this->page(['limit'=>25]);
		$backend = new class extends Zotero_SemanticSearch {
			public static $reply;
			protected static function http($body) { return self::$reply; }
		};
		$backend::$reply = ['state'=>'available','candidates'=>[$this->hit($batch['items'][0])]];
		$search = fn() => $backend::search($library,'solar',10);
		$this->assertTrue($this->finishPass(1));
		// Keep the search throttle clear until the upload needs a generation hint.
		setTestGenerationQueues('', '');
		$this->assertTrue($search()['partial']);
		$this->page(['acknowledgement'=>$batch['acknowledgement']]);
		$this->assertFalse($search()['partial']);
		setTestGenerationQueues();

		[$id,$hash] = $this->addLateUpload([1]);
		$this->assertSame(3,$this->discoveryPage(1,0,11)['scanned']);
		// Even after the empty (10,11] metadata range is confirmed, the upload still needs processing.
		$this->assertTrue($this->finishPass(1,10));
		$this->assertSame(0,$this->discoveryPage(1,0,11)['scanned']);
		$this->assertFalse($this->finishPass(1));
		$upload = Zotero_ItemEmbeddings::getItemsToProcess($library,1,(object)['pendingAttachments'=>true,'limit'=>1]);
		$this->assertSame(['items'=>[['itemID'=>(string)$id,'itemKey'=>'FILE2345']]],$upload);
		$refresh = Zotero_SemanticSearch::indexing($library,(object)['refresh'=>(object)['itemKeys'=>['FILE2345']]]);
		$this->assertSame([], $refresh['items']);
		$hints = [];
		Z_CONFIG::$SEMANTIC_INDEXING_QUEUE_URL = TEST_INDEXING_QUEUE_URL;
		setTestAWSSDK($this->mockQueue(function ($command) use (&$hints) {
			if ($command['QueueUrl'] === Z_CONFIG::$SEMANTIC_INDEXING_QUEUE_URL) throw new RuntimeException('Indexing unavailable');
			$hints[] = json_decode($command['MessageBody'],true);
		}));
		$result = $search();
		$this->assertSame([['libraryID'=>$library,'modelVersion'=>1,'sinceVersion'=>11,'upperVersion'=>11]],$hints);
		$this->assertSame(['partial'=>true,'items'=>[
			['itemKey'=>$batch['items'][0]['itemKey']]
		]], $result);

		Zotero_ItemEmbeddings::importItems($library,1,[(object)['itemKey'=>'FILE2345','sourceHash'=>$hash,'itemVersion'=>5,'failureCode'=>1]]);
		$this->assertTrue($this->finishPass(1));
		$this->assertTrue($search()['partial']);
		$this->page(['acknowledgement'=>$this->page()['acknowledgement']]);
		$this->assertFalse($search()['partial']);

		Zotero_ItemEmbeddings::importItems($library,2,[(object)['itemKey'=>'ABCD2345','itemVersion'=>10,'inputHash'=>hash('sha256',''),'vector'=>null]]);
		$this->assertFalse($search()['partial']);
		$backend::$reply = ['state'=>'preparing','candidates'=>[]];
		$this->expectException(HTTPException::class);
		$this->expectExceptionCode(503);
		$search();
	}

	public function testResumingSearchQueuesOneCatchUpAndOneUpgrade() {
		$library = $this->libraryID;
		$this->enroll();
		Zotero_DB::query('UPDATE libraryEmbeddingModels SET coveredLibraryVersion=9,
			indexLastDemand=NOW()-INTERVAL 100 DAY WHERE libraryID=? AND indexSelected=1',$library,$this->shard);
		// Desktop already has partial coverage on the upgrade model.
		Zotero_DB::query('UPDATE libraryEmbeddingModels SET coveredLibraryVersion=8 WHERE libraryID=? AND modelVersion=2',$library,$this->shard);
		$this->offer(2);
		Z_CONFIG::$SEMANTIC_INDEXING_QUEUE_URL = TEST_INDEXING_QUEUE_URL;
		$generation = [];
		$indexing = 0;
		setTestAWSSDK($this->mockQueue(function ($command) use (&$generation,&$indexing) {
			if ($command['QueueUrl'] === Z_CONFIG::$SEMANTIC_INDEXING_QUEUE_URL) {
				$indexing++;
				return;
			}
			$generation[] = json_decode($command['MessageBody'],true);
		}));
		$this->assertTrue(ReadySemanticSearch::search($library,'solar',5,[])['partial']);
		$rows = Zotero_LibraryEmbeddingModels::rows($library,$this->shard);
		$this->assertSame(2,$indexing);
		$this->assertSame([
			['libraryID'=>$library,'modelVersion'=>2,'sinceVersion'=>0,'upperVersion'=>10,'indexCacheID'=>$rows[2]['indexCacheID']],
			['libraryID'=>$library,'modelVersion'=>1,'sinceVersion'=>9,'upperVersion'=>10]
		],$generation);
	}

	public function testCoveredDesktopAndSearchReactivationSkipGeneration() {
		$library = $this->libraryID;
		$shard = $this->shard;
		$this->assertTrue($this->finishPass(1));
		$expire = fn() => Zotero_DB::query('UPDATE libraryEmbeddingModels SET clientLastDemand=NULL WHERE libraryID=? AND modelVersion=1',$library,$shard);
		$aws = Z_Core::$AWS;
		$sends = [];
		try {
			setTestAWSSDK($this->mockQueue(function ($command) use (&$sends) {
				$sends[] = json_decode($command['MessageBody'], true);
			}));
			$expire();
			Zotero_LibraryEmbeddingModels::request($library,1);
			$this->assertTrue(Zotero_LibraryEmbeddingModels::rows($library,$shard)[1]['clientDemand'] > 0);
			$expire();
			$this->assertNotNull(ReadySemanticSearch::recordSearch($library)['cacheID']);
			Zotero_ItemEmbeddings::importItems($library,2,[(object)['itemKey'=>'ABCD2345','itemVersion'=>10,'inputHash'=>hash('sha256',''),'vector'=>null],
				(object)['itemKey'=>'WXYZ2345','itemVersion'=>10,'inputHash'=>hash('sha256',''),'vector'=>null]]);
			$this->assertTrue($this->finishPass(2));
			$this->offer(2);
			Z_CONFIG::$SEMANTIC_INDEXING_QUEUE_URL = TEST_INDEXING_QUEUE_URL;
			ReadySemanticSearch::search($library,'solar',5,[]);
			$rows = Zotero_LibraryEmbeddingModels::rows($library,$shard);
			$this->assertNotNull($rows[2]['indexTargetVersion']);
			$this->assertSame([
				['libraryID'=>$library,'modelVersion'=>1], ['libraryID'=>$library,'modelVersion'=>2]
			], $sends);
		}
		finally { setTestAWSSDK($aws); }
	}

	public function testUpgradeWaitsForAnUploadPendingOnTheNewModel() {
		$library = $this->libraryID;
		$this->enroll();
		$this->assertTrue($this->finishPass(1));
		$this->assertTrue($this->finishPass(2,0,array_map(fn($key) => (object)[
			'itemKey'=>$key,'itemVersion'=>10,'inputHash'=>hash('sha256','fixture text'),'vector'=>[1,0,0]
		],['ABCD2345','WXYZ2345'])));

		// Both models cover version 11, but only model 1 has processed the late PDF.
		[,$hash] = $this->addLateUpload([1,2]);
		$this->assertTrue($this->finishPass(1,10));
		$this->assertTrue($this->finishPass(2,10));
		$file = (object)['itemKey'=>'FILE2345','sourceHash'=>$hash];
		$rows = fn() => Zotero_LibraryEmbeddingModels::rows($library,$this->shard);
		$index = function ($model) use ($library) {
			$request = (object)['modelVersion'=>$model,'limit'=>25,'maxResponseBytes'=>4194304];
			$page = ReadySemanticSearch::indexing($library,$request);
			$request->acknowledgement = $page['acknowledgement'];
			ReadySemanticSearch::indexing($library,$request);
			return array_column($page['items'],'itemKey');
		};
		Z_CONFIG::$SEMANTIC_INDEXING_QUEUE_URL = TEST_INDEXING_QUEUE_URL;
		try {
			Zotero_DB::query("INSERT INTO sdtFiles (sourceHash,packVersion,schemaVersion,processorType,processorVersion,size) VALUES (?,1,'1.2.0',1,15,14)",$hash);
			Zotero_AttachmentEmbeddings::register((object)['sourceHash'=>$hash,'modelVersion'=>1,'bytes'=>77]);
			Zotero_ItemEmbeddings::importItems($library,1,[$file]);
			$this->assertContains('FILE2345',$index(1));

			setTestAWSSDK($this->mockQueue(function ($command) use (&$job) {
				$job = json_decode($command['MessageBody']);
			}));
			$this->offer(2);
			$this->assertSame(1,$this->enroll());
			$this->assertNotContains('FILE2345',$index(2));
			$this->assertEquals(1,$rows()[1]['indexSelected']);
			$this->assertNull($rows()[2]['indexTargetVersion']);
			$this->assertSame($rows()[2]['indexCacheID'],$job->indexCacheID);
			$page = $this->discoveryPage(2,$job->sinceVersion,$job->upperVersion);
			$this->assertSame(['FILE2345'],array_column($page['items'],'itemKey'));

			Zotero_AttachmentEmbeddings::register((object)['sourceHash'=>$hash,'modelVersion'=>2,'bytes'=>77]);
			$this->assertTrue($this->finishPass(2,$job->sinceVersion,[$file],$job->indexCacheID));
			$this->assertContains('FILE2345',$index(2));
			$this->assertEquals(1,$rows()[2]['indexSelected']);
		}
		finally {
			Zotero_DB::query('DELETE FROM attachmentEmbeddings WHERE sourceHash=?',$hash);
			Zotero_DB::query('DELETE FROM sdtFiles WHERE sourceHash=?',$hash);
		}
	}

	public function testFailedSearchActivationPreservesDemandAndRetainedHits() {
		$aws = Z_Core::$AWS;
		try {
			$selection = ReadySemanticSearch::recordSearch($this->libraryID);
			$mock = new \Aws\MockHandler();
			$mock->append(new RuntimeException('Controlled failure'));
			$sent = [];
			setTestAWSSDK(new \Aws\Sdk(['region'=>'us-east-1','version'=>'latest','credentials'=>['key'=>'test','secret'=>'test'],
				'handler'=>function ($command,$request) use ($mock,&$sent) {
					$sent[] = [json_decode($command['MessageBody'])->sinceVersion, Zotero_DB::transactionInProgress()];
					return $mock($command,$request);
				}]));
			$hit = $this->hit($this->page()['items'][0]);
			Zotero_DB::query('UPDATE libraryEmbeddingModels SET clientLastDemand=NULL,indexLastDemand=NOW()-INTERVAL 100 DAY '
				. 'WHERE libraryID=? AND indexSelected=1', $this->libraryID, $this->shard);
			$this->assertSame($selection, ReadySemanticSearch::recordSearch($this->libraryID));
			$this->assertCount(1, Zotero_SemanticSearch::validateHits($this->libraryID,1,[$hit]));
			$this->assertSame('index', $this->page()['status']);
			$this->assertSame($selection, ReadySemanticSearch::recordSearch($this->libraryID));
			$this->assertSame([[0,false]], $sent);
			Zotero_DB::query('DELETE FROM libraryEmbeddingModels WHERE libraryID=?', $this->libraryID, $this->shard);
			$mock->append(new RuntimeException('First search unavailable'));
			try {
				ReadySemanticSearch::search($this->libraryID, 'solar', 5);
				$this->fail('First search requires a usable cache');
			}
			catch (HTTPException $e) { $this->assertSame(503, $e->getCode()); }
			$this->assertNotNull(Zotero_LibraryEmbeddingModels::rows($this->libraryID,$this->shard)[1]['indexCacheID']);
		}
		finally { setTestAWSSDK($aws); }
	}

	// Every confirmed range page can advance SQL, while replay remains harmless.
	public function testConfirmedRangePagesAdvanceTheExpectedCounter() {
		$this->assertSame(['status'=>'stop'],$this->page()); $this->enroll();
		$first=$this->page();
		$this->assertSame(0,$first['acknowledgement']->from);
		$this->assertSame(1,$first['acknowledgement']->to);
		$this->assertNotNull($first['acknowledgement']);
		$this->assertSame(json_encode($first),json_encode($this->page()));
		$last=$this->page(['acknowledgement'=>$first['acknowledgement']]);
		$this->assertSame(1,$last['acknowledgement']->from);
		$this->assertSame('WXYZ2345',$last['items'][0]['itemKey']);
		$done=$this->page(['acknowledgement'=>$last['acknowledgement']]);
		$this->assertSame(['status'=>'index','cacheID'=>$last['cacheID'],'items'=>[],'acknowledgement'=>null],$done);
		$this->assertSame($done,$this->page(['acknowledgement'=>$last['acknowledgement']]));
	}

	public function testByteLimitedPagesAndOversizedMetadataPreserveRangeProgress() {
		$this->enroll();
		$full=$this->page(['limit'=>25]);
		$maxBytes=max(1024,strlen(json_encode($full['items'][0]))+512+1);
		$first=$this->page(['limit'=>25,'maxResponseBytes'=>$maxBytes]);
		$this->assertLessThanOrEqual($maxBytes,strlen(json_encode($first)));
		$this->assertCount(1,$first['items']);
		$this->assertNotNull($first['acknowledgement']);
		$last=$this->page(['limit'=>25,'maxResponseBytes'=>$maxBytes,'acknowledgement'=>$first['acknowledgement']]);
		$this->assertCount(1,$last['items']);
		$this->assertNotSame($first['items'][0]['itemKey'],$last['items'][0]['itemKey']);
		$this->assertNotNull($last['acknowledgement']);
		Zotero_DB::query('UPDATE itemData SET value=? WHERE itemID=? AND fieldID=110',[str_repeat('x',4096),$this->items[1]],$this->shard);
		try {
			$this->page(['limit'=>25,'maxResponseBytes'=>1024]);
			$this->fail('An undersized request must not consume the result');
		}
		catch (HTTPException $e) { $this->assertSame(413,$e->getCode()); }
		$this->assertNull($this->page(['acknowledgement'=>$last['acknowledgement']])['acknowledgement']);
	}

	public function testOversizedFollowingItemDoesNotDiscardEarlierIndexingProgress() {
		$this->enroll();
		$first=$this->page();
		$maxBytes=max(1024,512+strlen(json_encode($first['items'][0]))+1);
		Zotero_DB::query('UPDATE itemData SET value=? WHERE itemID=? AND fieldID=110',[str_repeat('x',8192),$this->items[1]],$this->shard);
		$partial=$this->page(['limit'=>25,'maxResponseBytes'=>$maxBytes]);
		$this->assertCount(1,$partial['items']);
		$this->assertSame(1,$partial['acknowledgement']->to);
		try {
			$this->page(['limit'=>25,'maxResponseBytes'=>$maxBytes,'acknowledgement'=>$partial['acknowledgement']]);
			$this->fail('The next oversized result needs a larger request');
		}
		catch (HTTPException $e) { $this->assertSame(413,$e->getCode()); }
		$this->assertSame(1,(int)Zotero_DB::valueQuery('SELECT indexEmbeddingsVersion FROM libraryEmbeddingModels WHERE indexSelected=1 AND libraryID=?',$this->libraryID, $this->shard));
	}

	public function testMalformedAcknowledgementsCannotAdvanceProgress() {
		$this->enroll(); $first=$this->page();
		$receipt=$first['acknowledgement'];
		$extra=clone $receipt; $extra->unexpected=1;
		$wrongLibrary=clone $receipt; $wrongLibrary->libraryID++;
		foreach ([$extra,$wrongLibrary] as $bad) {
			try { $this->page(['acknowledgement'=>$bad]); $this->fail('Malformed receipt must not advance progress'); }
			catch (HTTPException $e) { $this->assertSame(400,$e->getCode()); }
		}
		$this->assertSame(0,$this->page()['acknowledgement']->from);
	}

	public function testRangePagesIsolateModelAndAdvanceAcrossOtherModelPublications() {
		$this->enroll(); $first=$this->page();
		Zotero_ItemEmbeddings::importItems($this->libraryID,2,[(object)['itemKey'=>'ABCD2345','itemVersion'=>10,'inputHash'=>hash('sha256','fixture text'),'vector'=>[0,1,0]],
			(object)['itemKey'=>'WXYZ2345','itemVersion'=>10,'inputHash'=>hash('sha256','fixture text'),'vector'=>[0,1,0]]]);
		$all=$this->page(['limit'=>25]);
		$this->assertSame([1,2],array_column($all['items'],'publicationVersion'));
		$this->assertSame([1,1],array_column($all['items'],'modelVersion'));
		$this->assertSame(1,(int)Zotero_DB::valueQuery('SELECT modelVersion FROM libraryEmbeddingModels WHERE indexSelected=1 AND libraryID=?',$this->libraryID, $this->shard));
		$next=$this->page(['limit'=>25,'acknowledgement'=>$first['acknowledgement']]);
		$this->assertSame(1,$next['acknowledgement']->from);
		$this->assertSame(4,$next['acknowledgement']->to);
		$this->assertSame([2],array_column($next['items'],'publicationVersion'));
		$done=$this->page(['acknowledgement'=>$next['acknowledgement']]);
		$this->assertNull($done['acknowledgement']);
		$this->assertSame([],$done['items']);
	}

	public function testAcknowledgementsCannotAdvanceBeyondPublishedHead() {
		$this->enroll();
		$last=$this->page(['limit'=>25]);
		$ack=clone $last['acknowledgement'];
		$ack->to++;
		$result=$this->page(['acknowledgement'=>$ack]);
		$this->assertSame(0,$result['acknowledgement']->from);
		Zotero_DB::query('UPDATE shardLibraries SET embeddingsVersion=4294967295 WHERE libraryID=?', $this->libraryID, $this->shard);
		Zotero_DB::query('UPDATE libraryEmbeddingModels SET indexEmbeddingsVersion=4294967294 WHERE indexSelected=1 AND libraryID=?', $this->libraryID, $this->shard);
		$this->assertLessThanOrEqual(512, strlen(json_encode($this->page(['maxResponseBytes' => 1024]))));
	}
	public function testRewindRequiresDrainedReset() {
		$this->enroll();
		try { $this->page(['reset'=>true]); $this->fail('Online reset must not exist'); }
		catch (HTTPException $e) { $this->assertSame(400,$e->getCode()); }
		Zotero_DB::query('UPDATE libraryEmbeddingModels SET indexEmbeddingsVersion=100 WHERE indexSelected=1 AND libraryID=?',$this->libraryID, $this->shard);
		try { $this->page(); $this->fail('Rewind requires maintenance'); }
		catch (HTTPException $e) { $this->assertSame(503,$e->getCode()); }
		// This fixture has no workers, ES operations or acknowledgements in flight.
		Zotero_DB::query('UPDATE libraryEmbeddingModels SET indexEmbeddingsVersion=0 WHERE libraryID=?',$this->libraryID, $this->shard);
		$this->assertSame(0,$this->page()['acknowledgement']->from);
	}
	public function testCurrentBindingsAndActiveLeasesRemainAuthoritative() {
		$this->enroll(); $page=$this->page(); $hit=$this->hit($page['items'][0]); $item=Zotero_Items::get($this->libraryID,$this->items[0]);
		Zotero_DB::beginTransaction(); Zotero_Libraries::updateVersionAndTimestamp($this->libraryID); $item->updateVersion($this->userID); Zotero_DB::commit();
		$this->assertSame(['ABCD2345'],array_column($this->page()['items'],'itemKey'));
		$this->assertCount(1,Zotero_SemanticSearch::validateHits($this->libraryID,1,[$hit]));
		$malformed = ['kind' => 'item', 'itemKey' => []];
		$this->assertCount(1, Zotero_SemanticSearch::validateHits($this->libraryID, 1, [$hit, $malformed, null]));
		Zotero_DB::beginTransaction(); Zotero_Libraries::updateVersionAndTimestamp($this->libraryID); $item->setField('title','Changed input'); $item->save(); Zotero_DB::commit();
		$this->assertSame([['itemKey'=>$item->key]],Zotero_SemanticSearch::validateHits($this->libraryID,1,[$hit]));
		$this->assertSame(0,$this->page()['acknowledgement']->from);
		Zotero_DB::query('UPDATE libraryEmbeddingModels SET clientLastDemand=FROM_UNIXTIME(?) WHERE libraryID=?',[time()-Z_CONFIG::$EMBEDDING_SQL_RETENTION_SECONDS-1,$this->libraryID], $this->shard); $this->assertSame('index',$this->page()['status']);
	}
	public function testCompletedRangeAcknowledgesAfterDemandAndSearchActivityExpire() {
		$this->enroll(); $last=$this->page(['limit'=>25]);
		Zotero_DB::query('UPDATE libraryEmbeddingModels SET clientLastDemand=FROM_UNIXTIME(?) WHERE libraryID=?',[time()-Z_CONFIG::$EMBEDDING_SQL_RETENTION_SECONDS-1,$this->libraryID], $this->shard);
		Zotero_DB::query('UPDATE libraryEmbeddingModels SET indexLastDemand=FROM_UNIXTIME(?) WHERE libraryID=?',[time()-Z_CONFIG::$SEMANTIC_SEARCH_RETENTION_SECONDS-1,$this->libraryID], $this->shard);
		$this->assertSame(['status'=>'stop'],$this->page(['acknowledgement'=>$last['acknowledgement']]));
		$this->assertSame(2,(int)Zotero_DB::valueQuery('SELECT indexEmbeddingsVersion FROM libraryEmbeddingModels WHERE indexSelected=1 AND libraryID=?',$this->libraryID, $this->shard));
	}
	public function testFirstUseAndDiscoveryPreferCoverageWhileAnExistingSelectionNeedsAnOffer() {
		$library = $this->libraryID;
		$model = Z_CONFIG::$EMBEDDING_MODELS[1];
		Z_CONFIG::$EMBEDDING_MODELS = [2=>$model, 11=>$model, 1=>$model, 12=>['advertised'=>false] + $model];
		$rows = fn() => Zotero_LibraryEmbeddingModels::rows($library, $this->shard);
		Zotero_DB::query('UPDATE libraryEmbeddingModels SET clientLastDemand=NULL WHERE libraryID=?',$library,$this->shard);
		$this->assertSame([], Zotero_LibraryEmbeddingModels::coveredVersions($rows()));
		$unavailable = new class extends Zotero_SemanticSearch {
			protected static function http($body) { return []; }
		};
		try {
			$unavailable::recordSearch($library);
			$this->fail('First search requires a query-ready advertised model');
		}
		catch (HTTPException $e) { $this->assertSame(503, $e->getCode()); }
		$this->assertNull(Zotero_LibraryEmbeddingModels::selected($rows()));
		$this->assertSame(11, $this->enroll());
		Z_CONFIG::$EMBEDDING_MODELS[14] = $model;
		Zotero_LibraryEmbeddingModels::request($library, 14);
		Zotero_DB::query('UPDATE libraryEmbeddingModels SET coveredLibraryVersion=0 WHERE libraryID=? AND modelVersion IN (1,14)', $library, $this->shard);
		$this->assertSame([14, 1], Zotero_LibraryEmbeddingModels::coveredVersions($rows()));
		$this->assertSame([1], Zotero_LibraryEmbeddingModels::coveredVersions($rows(),1));
		$this->assertSame([14, 1], Zotero_LibraryEmbeddingModels::coveredVersions($rows(),1,14));
		Z_CONFIG::$EMBEDDING_DESKTOP_UPGRADE_TARGET = 14;
		$this->assertSame(14, Zotero_LibraryEmbeddingModels::desktopUpgradeTarget());
		$this->assertSame(11, $this->enroll());
		$this->assertNull($rows()[14]['indexCacheID']);
		Z_CONFIG::$EMBEDDING_DESKTOP_UPGRADE_TARGET = 12;
		$this->offer(14);
		$this->assertNull(Zotero_LibraryEmbeddingModels::desktopUpgradeTarget());
		$this->assertNull(Zotero_LibraryEmbeddingModels::upgradeTarget($library + 1));
		$this->assertSame(14, Zotero_LibraryEmbeddingModels::upgradeTarget($library));
		$this->assertSame(11, $this->enroll());
		$this->assertNotNull($rows()[14]['indexCacheID']);
		Z_CONFIG::$EMBEDDING_MODELS[14]['advertised'] = false;
		$this->assertNull(Zotero_LibraryEmbeddingModels::upgradeTarget($library));
		$this->assertSame(11, $this->enroll());
		$this->assertNull($rows()[14]['indexCacheID']);
	}

	public function testFirstSearchIndexesTheNewestReadyCoveredModelAndQueuesTheUpgrade() {
		$library = $this->libraryID;
		$shard = $this->shard;
		Z_CONFIG::$EMBEDDING_MODELS[3] = Z_CONFIG::$EMBEDDING_MODELS[4] = Z_CONFIG::$EMBEDDING_MODELS[1];
		Z_CONFIG::$EMBEDDING_MODELS[2]['advertised'] = true;
		$this->offer(4);
		Z_CONFIG::$SEMANTIC_INDEXING_QUEUE_URL = TEST_INDEXING_QUEUE_URL;
		Zotero_LibraryEmbeddingModels::request($library,1);
		Zotero_DB::query('UPDATE libraryEmbeddingModels SET coveredLibraryVersion=10 WHERE libraryID=? AND modelVersion=2',$library,$shard);
		Zotero_DB::query('INSERT INTO libraryEmbeddingModels (libraryID,modelVersion,coveredLibraryVersion) VALUES (?,3,0)',$library,$shard);
		$sent = [];
		setTestAWSSDK($this->mockQueue(function ($command) use (&$sent) {
			$this->assertFalse(Zotero_DB::transactionInProgress());
			$sent[] = [$command['QueueUrl'],json_decode($command['MessageBody'])->modelVersion];
		}));
		$search = new class extends Zotero_SemanticSearch {
			public static $probes = [];
			protected static function http($body) {
				self::$probes[] = [$body['readyModel'],Zotero_DB::transactionInProgress()];
				if ($body['readyModel'] === 3) throw new HTTPException('Unavailable',503);
				return $body;
			}
		};
		$search::search($library,'solar',5,[]);
		$this->assertSame([[3,false],[2,false]], $search::$probes);
		$rows = Zotero_LibraryEmbeddingModels::rows($library,$shard);
		$this->assertEquals(1, $rows[2]['indexSelected']);
		$this->assertSame([[TEST_BACKFILL_QUEUE_URL,4],[Z_CONFIG::$SEMANTIC_INDEXING_QUEUE_URL,2],[Z_CONFIG::$SEMANTIC_INDEXING_QUEUE_URL,4]], $sent);
		$this->assertSame(2, $search::recordSearch($library)['modelVersion']);
		$this->assertCount(2, $search::$probes);
	}

	public function testFirstSearchJoinsAnActiveBackfill() {
		$library = $this->libraryID;
		Zotero_LibraryEmbeddingModels::request($library,1);
		Z_CONFIG::$EMBEDDING_MODELS[2]['advertised'] = true;
		Zotero_DB::query('UPDATE libraryEmbeddingModels SET clientLastDemand=NOW()-INTERVAL ? SECOND
			WHERE libraryID=? AND modelVersion=2',[Z_CONFIG::$EMBEDDING_SQL_RETENTION_SECONDS + 1,$library],$this->shard);
		$rows = Zotero_LibraryEmbeddingModels::rows($library,$this->shard);
		$this->assertSame([2,1], Zotero_LibraryEmbeddingModels::advertisedVersions());
		$this->assertSame([1,2], Zotero_LibraryEmbeddingModels::searchCandidates($rows));
		setTestAWSSDK($this->mockQueue(function ($command) use (&$job) {
			$job = json_decode($command['MessageBody']);
		}));
		$this->assertSame(1, $this->enroll());
		$this->assertSame(10,$job->upperVersion);
	}

	public function testSearchAndUpgradeShareTheBackfillQueueUntilCovered() {
		$library = $this->libraryID;
		$shard = $this->shard;
		$jobs = [];
		setTestAWSSDK($this->mockQueue(function ($command) use (&$jobs) {
			$this->assertFalse(Zotero_DB::transactionInProgress());
			$jobs[] = [json_decode($command['MessageBody'])->modelVersion, $command['QueueUrl']];
		}));
		Zotero_DB::query('DELETE FROM libraryEmbeddingModels WHERE libraryID=?',$library,$shard);
		Zotero_LibraryEmbeddingModels::request($library,1);
		Z_CONFIG::$EMBEDDING_MODELS[1]['advertised'] = false;
		Z_CONFIG::$EMBEDDING_MODELS[2]['advertised'] = true;
		$this->assertSame(2,$this->enroll());
		// Desktop stops requesting the only other build. The next search is still within the refresh hour.
		Zotero_DB::query('UPDATE libraryEmbeddingModels SET clientLastDemand=NULL WHERE libraryID=? AND modelVersion=1',$library,$shard);
		$this->assertSame(2,$this->enroll());
		$this->assertSame(2,$this->enroll());
		// Reactivate search with no desktop demand. Model 2 and its upgrade are admitted together.
		Zotero_DB::query('UPDATE libraryEmbeddingModels SET indexLastDemand=NOW()-INTERVAL 100 DAY WHERE libraryID=? AND indexSelected=1',$library,$shard);
		Z_CONFIG::$EMBEDDING_MODELS[3] = Z_CONFIG::$EMBEDDING_MODELS[2];
		$this->offer(3);
		$this->assertSame(2,$this->enroll());
		$this->assertSame([[1,TEST_BACKFILL_QUEUE_URL], [2,TEST_BACKFILL_QUEUE_URL],
			[2,TEST_BACKFILL_QUEUE_URL], [3,TEST_BACKFILL_QUEUE_URL]], $jobs);
	}

	public function testFirstSearchRechecksCoverageAfterAReadinessProbe() {
		$library = $this->libraryID;
		$shard = $this->shard;
		Z_CONFIG::$EMBEDDING_MODELS[2]['advertised'] = true;
		Zotero_DB::query('UPDATE libraryEmbeddingModels SET coveredLibraryVersion=0 WHERE libraryID=?',$library,$shard);
		$search = new class extends Zotero_SemanticSearch {
			public static $duringProbe;
			protected static function http($body) {
				(self::$duringProbe)($body['readyModel']);
				return $body;
			}
		};
		$search::$duringProbe = function ($model) use ($library,$shard) {
			if ($model === 2) {
				Zotero_DB::query('DELETE FROM libraryEmbeddingModels WHERE libraryID=? AND modelVersion=2',$library,$shard);
			}
		};
		$this->assertSame(1, $search::recordSearch($library)['modelVersion']);
	}

	public function testEvictionDetachesBothCachesAndFencesTheOldReceipt() {
		$library = $this->libraryID;
		$shard = $this->shard;
		$a = ReadySemanticSearch::recordSearch($library)['cacheID'];
		$receipt = $this->page()['acknowledgement'];
		$this->assertTrue($this->finishPass(1));
		$b = str_repeat('b', 32);
		Zotero_DB::query('UPDATE libraryEmbeddingModels SET indexCacheID=? WHERE libraryID=? AND modelVersion=2', [$b,$library], $shard);
		Zotero_DB::query('UPDATE libraryEmbeddingModels SET indexLastDemand=NOW()-INTERVAL 120 DAY WHERE libraryID=? AND indexSelected=1', $library, $shard);
		Zotero_LibraryEmbeddingModels::purge($shard, [$library-1,0]);
		$this->assertSame('stop', $this->page()['status']);
		$this->assertSame($a, ReadySemanticSearch::recordSearch($library)['cacheID']);
		Zotero_DB::query('UPDATE libraryEmbeddingModels SET indexLastDemand=NOW()-INTERVAL 181 DAY WHERE libraryID=? AND indexSelected=1', $library, $shard);
		Zotero_LibraryEmbeddingModels::purge($shard, [$library-1,0]);
		foreach ([1=>$a,2=>$b] as $model=>$retired) {
			$this->assertSame(['status'=>'detached'], Zotero_SemanticSearch::indexing($library,(object)['modelVersion'=>$model,'checkCache'=>$retired]));
		}
		$this->assertEquals(10, Zotero_LibraryEmbeddingModels::rows($library,$shard)[1]['coveredLibraryVersion']);
		$this->assertNotSame($a, ReadySemanticSearch::recordSearch($library)['cacheID']);
		$again = $this->page(['acknowledgement'=>$receipt]);
		$this->assertSame(0, $again['acknowledgement']->from);
		$this->assertCount(2, Zotero_ItemEmbeddings::getChanges($library,['modelVersion'=>1])['items']);
	}

	public function testSearchPreparesOfferedModelAndServesOldModelUntilIndexAndQueriesAreReady() {
		$library = $this->libraryID;
		$shard = $this->shard;
		$aws = Z_Core::$AWS;
		$mock = new \Aws\MockHandler();
		$mock->append(new \Aws\Result(['MessageId'=>'activation']), new RuntimeException('Queue unavailable'),
			new \Aws\Result(['MessageId'=>'preparation']));
		setTestAWSSDK(new \Aws\Sdk(['region'=>'us-east-1','version'=>'latest','credentials'=>['key'=>'test','secret'=>'test'],'handler'=>$mock]));
		// Only the query host is simulated. The public indexing exchange and both SQL clocks are real.
		$search = new class extends Zotero_SemanticSearch {
			public static $ready = false, $onProbe, $queriedModel;
			protected static function http($body) {
				if (isset($body['text'])) {
					self::$queriedModel = $body['modelVersion'];
					return ['state'=>'available','candidates'=>[]];
				}
				if (self::$onProbe) (self::$onProbe)();
				return ['readyModel'=>self::$ready ? $body['readyModel'] : null];
			}
		};
		$page = fn($receipt=null) => $search::indexing($library,(object)array_filter([
			'modelVersion'=>2,'limit'=>25,'maxResponseBytes'=>100000,'acknowledgement'=>$receipt]));
		$rows = fn() => Zotero_LibraryEmbeddingModels::rows($library,$shard);
		try {
			$this->enroll();
			Zotero_DB::query('UPDATE libraryEmbeddingModels SET coveredLibraryVersion=7,clientLastDemand=NULL WHERE libraryID=? AND modelVersion=2',$library,$shard);
			$this->offer(2);
			$this->assertSame(['partial'=>true,'items'=>[]], $search::search($library,'solar',5));
			$this->assertSame(1,$search::$queriedModel);
			$cache = $rows()[2]['indexCacheID'];
			$this->assertNotNull($cache);
			$firstHint = $mock->getLastCommand();
			$search::search($library,'solar',5);
			$this->assertSame($firstHint,$mock->getLastCommand());
			// Refreshing demand retries the failed send for this cache.
			Zotero_DB::query('UPDATE libraryEmbeddingModels SET indexLastDemand=NOW()-INTERVAL 1 DAY WHERE libraryID=? AND indexSelected=1',$library,$shard);
			$search::search($library,'solar',5);
			$original = $rows();
			$this->assertNotSame($firstHint,$mock->getLastCommand());
			$hint = json_decode($mock->getLastCommand()['MessageBody']);
			$this->assertSame($cache,$hint->indexCacheID);
			$this->assertSame(0,$hint->sinceVersion);
			$this->assertSame(10,$hint->upperVersion);
			$page();
			$this->assertEquals(1,$rows()[1]['indexSelected']);
			$this->assertTrue($this->finishPass(2,0,[(object)['itemKey'=>'ABCD2345','itemVersion'=>10,'inputHash'=>hash('sha256',''),'vector'=>null],
				(object)['itemKey'=>'WXYZ2345','itemVersion'=>10,'inputHash'=>hash('sha256','fixture text'),'vector'=>[1,0,0]]]));
			$this->assertNull($rows()[2]['indexTargetVersion']); // Ordinary imports only advance SQL coverage.
			$this->assertTrue($this->finishPass(2,0,[],str_repeat('f',32)));
			$this->assertNull($rows()[2]['indexTargetVersion']);
			$this->assertTrue($this->finishPass(2,0,[],$cache));
			$results = $page();
			$this->assertNotNull($results['acknowledgement']);
			$page($results['acknowledgement']);
			$this->assertEquals(1, $rows()[1]['indexSelected']);
			$search::$ready = true;
			$search::$onProbe = fn() => Zotero_LibraryEmbeddingModels::$upgradeOfferForLibrary = null;
			$page();
			$this->assertEquals(1, $rows()[1]['indexSelected']);
			$this->offer(2);
			// Another publication and a metadata write arrive after B's durable target was captured.
			$target = (int)$rows()[2]['indexTargetVersion'];
			Zotero_ItemEmbeddings::importItems($library,2,[(object)['itemKey'=>'WXYZ2345','itemVersion'=>10,
				'expectedPublicationVersion'=>$target,'inputHash'=>hash('sha256','fixture text'),'vector'=>[0,1,0]]]);
			$this->assertGreaterThan($target, (int)Zotero_DB::valueQuery('SELECT embeddingsVersion FROM shardLibraries WHERE libraryID=?',$library,$shard));
			$this->assertTrue($this->finishPass(2)); // A redelivered completion cannot move the target.
			$this->assertEquals($target, $rows()[2]['indexTargetVersion']);
			$search::$onProbe = fn() => Zotero_DB::query('UPDATE shardLibraries SET version=version+1 WHERE libraryID=?',$library,$shard);
			$page();
			$final = $rows();
			$this->assertEquals(1, $final[2]['indexSelected']);
			$this->assertNull($final[1]['indexCacheID']);
			$this->assertSame($original[1]['searchDemand'],$final[2]['searchDemand']);
			$this->assertSame($original[2]['clientDemand'],$final[2]['clientDemand']);
			$search::search($library,'solar',5);
			$this->assertSame(2,$search::$queriedModel);
		}
		finally { setTestAWSSDK($aws); }
	}

	public function testSupersededOfferCannotPromoteAndReleasesItsCache() {
		$library = $this->libraryID;
		$this->enroll();
		$aws = Z_Core::$AWS;
		setTestAWSSDK($this->mockQueue(function () {}));
		try {
			$this->offer(2);
			$this->assertSame(1,$this->enroll());
			Zotero_ItemEmbeddings::importItems($library,2,[(object)['itemKey'=>'ABCD2345','itemVersion'=>10,'inputHash'=>hash('sha256','fixture text'),'vector'=>[1,0,0]]]);
			Z_CONFIG::$EMBEDDING_MODELS[3] = Z_CONFIG::$EMBEDDING_MODELS[2];
			$this->offer(3);
			Zotero_DB::query('UPDATE libraryEmbeddingModels SET clientLastDemand=NULL,indexTargetVersion=0 WHERE libraryID=? AND modelVersion=2',$library,$this->shard);
			$ready = new class extends Zotero_SemanticSearch {
				protected static function http($body) { return ['readyModel'=>$body['readyModel']]; }
			};
			$ready::indexing($library,(object)['modelVersion'=>2,'limit'=>25,'maxResponseBytes'=>100000]);
			$this->assertSame(1,$this->enroll());
			$rows = Zotero_LibraryEmbeddingModels::rows($library,$this->shard);
			$this->assertEquals(1,$rows[1]['indexSelected']);
			$this->assertNull($rows[2]['indexCacheID']);
			$this->assertSame($rows[1]['searchDemand'],$rows[2]['searchDemand']);
			$this->assertNotNull($rows[3]['indexCacheID']);
			// The scheduled sweep also detaches a retired candidate when no successor is prepared.
			unset(Z_CONFIG::$EMBEDDING_MODELS[3]);
			Zotero_LibraryEmbeddingModels::purge($this->shard,[$library-1,0]);
			$rows = Zotero_LibraryEmbeddingModels::rows($library,$this->shard);
			$retained = fn() => (int)Zotero_DB::valueQuery('SELECT COUNT(*) FROM itemEmbeddings WHERE libraryID=? AND modelVersion=2',$library,$this->shard);
			$this->assertSame(1,$retained());
			$this->assertNull($rows[3]['indexCacheID']);
			$this->assertSame($rows[1]['searchDemand'],$rows[3]['searchDemand']);
			Zotero_DB::query('UPDATE libraryEmbeddingModels SET indexLastDemand=NOW()-INTERVAL 181 DAY WHERE libraryID=? AND modelVersion=2',$library,$this->shard);
			Zotero_LibraryEmbeddingModels::purge($this->shard,[$library-1,0]);
			$this->assertSame(0,$retained());
		}
		finally { setTestAWSSDK($aws); }
	}

	public function testSweepReleasesRetiredServingModelForTheNextSearch() {
		$this->enroll();
		Zotero_DB::query('UPDATE libraryEmbeddingModels SET indexLastDemand=NOW()-INTERVAL 100 DAY WHERE libraryID=? AND indexSelected=1',$this->libraryID,$this->shard);
		unset(Z_CONFIG::$EMBEDDING_MODELS[1]); $this->assertSame(['status'=>'stop'],$this->page());
		Z_CONFIG::$EMBEDDING_MODELS[2]['advertised'] = true;
		Zotero_LibraryEmbeddingModels::purge($this->shard,[$this->libraryID-1,0]);
		$this->assertSame(2,$this->enroll());
		$this->assertEquals(2,Zotero_DB::valueQuery('SELECT COUNT(*) FROM itemEmbeddings WHERE libraryID=? AND modelVersion=1',$this->libraryID,$this->shard));
	}
	public function testRefreshHooksWaitForCommitAndCannotUndoSourceWrites() {
		$this->enroll();
		$aws=Z_Core::$AWS; $sent=[];
		setTestAWSSDK($this->mockQueue(function ($command) use (&$sent) {
			$sent[]=json_decode($command['MessageBody'],true);
			if (count($sent)>1) throw new \Aws\Exception\AwsException('Controlled failure',new \Aws\Command('SendMessage'));
		}));
		Z_CONFIG::$SEMANTIC_INDEXING_QUEUE_URL = TEST_INDEXING_QUEUE_URL;
		try {
			$item=Zotero_Items::get($this->libraryID,$this->items[0]);
			Zotero_DB::beginTransaction(); Zotero_Libraries::updateVersionAndTimestamp($this->libraryID);
			$item->setField('itemTypeID',Zotero_ItemTypes::getID('report')); $item->save();
			$this->assertSame([],$sent); Zotero_DB::commit(); Zotero_SemanticSearch::flushRefreshes();
			$this->assertSame(['libraryID'=>$this->libraryID,'refresh'=>['itemKeys'=>['ABCD2345']]],$sent[0]);
			$this->assertSame(0,(int)Zotero_DB::valueQuery('SELECT COUNT(*) FROM itemEmbeddings WHERE itemID=?',$this->items[0],$this->shard));
			Zotero_ItemEmbeddings::importItems($this->libraryID,1,[(object)['itemKey'=>$item->key,'itemVersion'=>(int)$item->version,'inputHash'=>hash('sha256','fixture text'),'vector'=>[1,0,0]]]);
			Zotero_DB::beginTransaction(); Zotero_Libraries::updateVersionAndTimestamp($this->libraryID);
			$item->setField('itemTypeID',Zotero_ItemTypes::getID('book')); $item->setField('title','Queue failure'); $item->save(); Zotero_DB::commit(); Zotero_SemanticSearch::flushRefreshes();
			$this->assertSame('Queue failure',Zotero_Items::get($this->libraryID,$this->items[0])->getField('title'));
			$this->assertGreaterThanOrEqual(2,count($sent));
			Zotero_DB::query('UPDATE libraryEmbeddingModels SET indexLastDemand=NULL,clientLastDemand=FROM_UNIXTIME(?) WHERE libraryID=?',[time()-Z_CONFIG::$EMBEDDING_SQL_RETENTION_SECONDS-1,$this->libraryID], $this->shard);
			$this->assertSame(1,Zotero_LibraryEmbeddingModels::purge($this->shard,[$this->libraryID-1,0],100)['deleted']);
			Zotero_SemanticSearch::flushRefreshes(); $afterPurge=count($sent);
			$this->assertSame(0,Zotero_LibraryEmbeddingModels::purge($this->shard,[$this->libraryID-1,0],100)['deleted']);
			Zotero_SemanticSearch::flushRefreshes(); $this->assertCount($afterPurge,$sent);

		}
		finally { setTestAWSSDK($aws); }
	}

	public function testFailedRefreshStillSendsTheNextLibraryHint() {
		$this->enroll();
		$other = Zotero_Libraries::add('user', $this->shard);
		$aws = Z_Core::$AWS;
		$sent = [];
		try {
			Z_CONFIG::$SEMANTIC_INDEXING_QUEUE_URL = TEST_INDEXING_QUEUE_URL;
			setTestAWSSDK($this->mockQueue(function ($command) use (&$sent) {
				$id = json_decode($command['MessageBody'], true)['libraryID'];
				if ($id === $this->libraryID) throw new RuntimeException('Controlled queue failure');
				$sent[] = $id;
			}));
			Zotero_DB::query('INSERT INTO libraryEmbeddingModels (libraryID,modelVersion,indexSelected,indexCacheID,indexLastDemand) VALUES (?,1,1,MD5(RAND()),NOW())', $other, $this->shard);
			Zotero_SemanticSearch::queueRefresh($this->libraryID);
			Zotero_SemanticSearch::queueRefresh($other);
			Zotero_SemanticSearch::flushRefreshes();
			$this->assertSame([$other], $sent);
		}
		finally {
			setTestAWSSDK($aws);
			Zotero_DB::query('DELETE FROM shardLibraries WHERE libraryID=?', $other, $this->shard);
			Zotero_DB::query('DELETE FROM libraries WHERE libraryID=?', $other);
		}
	}

	public function testRefreshesCoalesceAndFollowDeleteClearAndErasure() {
		$aws=Z_Core::$AWS; $sent=[];
		setTestAWSSDK($this->mockQueue(function ($command) use (&$sent) {
			if ($command['QueueUrl']===Z_CONFIG::$SEMANTIC_INDEXING_QUEUE_URL) $sent[]=json_decode($command['MessageBody'],true);
		}));
		Z_CONFIG::$SEMANTIC_INDEXING_QUEUE_URL = TEST_INDEXING_QUEUE_URL;
		try {
			Zotero_SemanticSearch::queueRefresh($this->libraryID,['ABCD2345']);
			Zotero_SemanticSearch::flushRefreshes();
			$this->assertSame([],$sent); // Configuring the queue does not opt every library into ES maintenance.
			$this->enroll();
			$alphabet='23456789ABCDEFGHIJKLMNPQRSTUVWXYZ';
			for ($i=0;$i<50;$i++) {
				$key=$i===0 ? '23456789' : 'ABCD23'.$alphabet[$i%strlen($alphabet)].$alphabet[intdiv($i,strlen($alphabet))];
				Zotero_DB::beginTransaction(); Zotero_SemanticSearch::queueRefresh($this->libraryID,[$key]); Zotero_DB::commit();
			}
			Zotero_SemanticSearch::queueRefresh($this->libraryID,['23456789']);
			$this->assertSame([],$sent); Zotero_SemanticSearch::flushRefreshes();
			$this->assertCount(2,$sent); $this->assertCount(25,$sent[0]['refresh']['itemKeys']); $this->assertCount(25,$sent[1]['refresh']['itemKeys']);
			$this->assertSame('23456789',$sent[0]['refresh']['itemKeys'][0]);
			Zotero_DB::beginTransaction(); Zotero_Libraries::updateVersionAndTimestamp($this->libraryID);
			Zotero_Items::delete($this->libraryID,'ABCD2345'); Zotero_DB::commit(); Zotero_SemanticSearch::flushRefreshes();
			$this->assertSame(['itemKeys'=>['ABCD2345']],$sent[2]['refresh']);
			Zotero_DB::beginTransaction();
			Zotero_Libraries::updateVersionAndTimestamp($this->libraryID);
			$noteID = Zotero_ID::get('items');
			$this->items[] = $noteID;
			Zotero_DB::query('INSERT INTO items (itemID,libraryID,itemTypeID,`key`,version,dateAdded,dateModified,serverDateModified) '
				. "VALUES (?,?,?,'NNTE2345',10,NOW(),NOW(),NOW())",
				[$noteID, $this->libraryID, Zotero_ItemTypes::getID('note')], $this->shard);
			Zotero_Items::delete($this->libraryID, 'NNTE2345');
			Zotero_DB::commit();
			Zotero_SemanticSearch::flushRefreshes();
			$this->assertSame(['itemKeys'=>['NNTE2345']],$sent[3]['refresh']);
			Zotero_DB::beginTransaction(); Zotero_Libraries::updateVersionAndTimestamp($this->libraryID);
			$item=new Zotero_Item('book'); $item->libraryID=$this->libraryID; $item->key='ABCD2345';
			$item->setField('title','Recreated'); $item->save($this->userID);
			$this->items[]=$item->id; Zotero_DB::commit(); Zotero_SemanticSearch::flushRefreshes();
			$this->assertSame(['itemKeys'=>['ABCD2345']],$sent[4]['refresh']);
			Zotero_DB::beginTransaction();
			Zotero_Libraries::clearAllData($this->libraryID);
			Zotero_DB::query('DELETE FROM users WHERE userID=?',$this->userID);
			Zotero_DB::query('DELETE FROM shardLibraries WHERE libraryID=?',$this->libraryID,$this->shard);
			Zotero_DB::query('DELETE FROM libraries WHERE libraryID=?',$this->libraryID);
			$this->assertCount(5,$sent); Zotero_DB::commit(); Zotero_SemanticSearch::flushRefreshes();
			$this->assertSame(['libraryID'=>$this->libraryID,'refresh'=>[]],$sent[5]);
			// A delayed worker must discard the erased library even if its shard route is cached.
			$this->assertNull(Zotero_LibraryEmbeddingModels::getProcessingShard($this->libraryID, 1));

		}
		finally { setTestAWSSDK($aws); }
	}

	public function testRefreshHintsCoalesceAcrossRollbackAndWaitForTransactionEnd() {
		$this->enroll();
		$aws=Z_Core::$AWS; $sent=[];
		setTestAWSSDK($this->mockQueue(function ($command) use (&$sent) {
			if ($command['QueueUrl']===Z_CONFIG::$SEMANTIC_INDEXING_QUEUE_URL) $sent[]=json_decode($command['MessageBody'],true);
		}));
		Z_CONFIG::$SEMANTIC_INDEXING_QUEUE_URL = TEST_INDEXING_QUEUE_URL;
		try {
			Zotero_DB::beginTransaction();
			Zotero_SemanticSearch::queueRefresh($this->libraryID,['ABCD2345']);
			Zotero_DB::beginTransaction(); Zotero_DB::commit();
			Zotero_SemanticSearch::flushRefreshes(); $this->assertSame([],$sent);
			Zotero_DB::commit();
			Zotero_SemanticSearch::queueRefresh($this->libraryID,['WXYZ2345']);
			Zotero_DB::beginTransaction();
			Zotero_SemanticSearch::queueRefresh($this->libraryID);
			Zotero_DB::rollback();
			Zotero_DB::beginTransaction(); Zotero_DB::commit();
			$this->assertSame([],$sent); Zotero_SemanticSearch::flushRefreshes();
			$this->assertSame([['libraryID'=>$this->libraryID,'refresh'=>[]]],$sent);
			$current=Zotero_SemanticSearch::indexing($this->libraryID,(object)['refresh'=>(object)['itemKeys'=>['ABCD2345','WXYZ2345']]]);
			$this->assertCount(2,$current['items']); // The redundant hint still sees both valid publications.
			$item=Zotero_Items::get($this->libraryID,$this->items[0]);
			Zotero_DB::beginTransaction(); Zotero_Libraries::updateVersionAndTimestamp($this->libraryID);
			$item->setField('itemTypeID',Zotero_ItemTypes::getID('report')); $item->save(); Zotero_DB::rollback();
			Zotero_DB::beginTransaction(); Zotero_DB::commit();
			Zotero_SemanticSearch::flushRefreshes(); $this->assertCount(2,$sent);
			Zotero_Items::unload($item->id);
			$item=Zotero_Items::get($this->libraryID,$this->items[0]);
			Zotero_DB::beginTransaction(); Zotero_Libraries::updateVersionAndTimestamp($this->libraryID);
			$item->setField('url','https://example.org/study'); $item->save(); Zotero_DB::commit();
			Zotero_SemanticSearch::flushRefreshes(); $this->assertCount(2,$sent);
			$row=Zotero_DB::rowQuery('SELECT checkedItemVersion FROM itemEmbeddings WHERE itemID=?',$item->id,$this->shard);
			$this->assertSame(['checkedItemVersion'=>null],$row);
		}
		finally { setTestAWSSDK($aws); }
	}

	public function testRefreshSnapshotIsIndependentOfIndexingProgressAndSearchActivity() {
		$read=fn($keys)=>Zotero_SemanticSearch::indexing($this->libraryID,(object)['refresh'=>(object)['itemKeys'=>$keys]]);
		// No search participation row or active lease is needed to remove stale cache entries.
		Zotero_DB::query('DELETE FROM libraryEmbeddingModels WHERE libraryID=?',$this->libraryID, $this->shard);
		$state=$read(['ABCD2345','WXYZ2345']);
		$this->assertSame('refresh',$state['status']); $this->assertSame(2,$state['head']); $this->assertCount(2,$state['items']);
		$this->assertSame(1,$state['items'][0]['publicationVersion']);
		$this->assertCount(2,$read(['ABCD2345','WXYZ2345','ABCD2345'])['items']);
		Zotero_DB::query('DELETE FROM itemEmbeddings WHERE itemID=?',$this->items[0],$this->shard);
		$this->assertCount(1,$read(['ABCD2345','WXYZ2345'])['items']);
		$this->assertFalse(Zotero_DB::valueQuery('SELECT indexLastDemand FROM libraryEmbeddingModels WHERE indexSelected=1 AND libraryID=?',$this->libraryID, $this->shard));
		$this->assertSame(2,(int)Zotero_DB::valueQuery('SELECT embeddingsVersion FROM shardLibraries WHERE libraryID=?',$this->libraryID,$this->shard));
		Zotero_DB::query('DELETE FROM shardLibraries WHERE libraryID=?',$this->libraryID,$this->shard);
		Zotero_DB::query('DELETE FROM users WHERE userID=?',$this->userID);
		Zotero_DB::query('DELETE FROM libraries WHERE libraryID=?',$this->libraryID);
		$this->assertSame(['status'=>'gone'],$read(['ABCD2345']));
		$this->assertSame(['status'=>'stop'],$this->page());
	}

	public function testEmbeddingDemandDoesNotRecordServerSearchActivity() {
		Zotero_LibraryEmbeddingModels::request($this->libraryID,1);
		Zotero_ItemEmbeddings::getChanges($this->libraryID,['modelVersion'=>1]);
		$this->assertFalse(Zotero_DB::valueQuery('SELECT indexLastDemand FROM libraryEmbeddingModels WHERE indexSelected=1 AND libraryID=?',$this->libraryID, $this->shard));
		$this->enroll();
		Zotero_DB::query('UPDATE libraryEmbeddingModels SET indexLastDemand=DATE_SUB(NOW(),INTERVAL 10 SECOND) WHERE libraryID=?',$this->libraryID, $this->shard);
		$last=Zotero_DB::valueQuery('SELECT indexLastDemand FROM libraryEmbeddingModels WHERE indexSelected=1 AND libraryID=?',$this->libraryID, $this->shard);
		Zotero_LibraryEmbeddingModels::request($this->libraryID,1);
		Zotero_ItemEmbeddings::getChanges($this->libraryID,['modelVersion'=>1]);
		$this->assertSame($last,Zotero_DB::valueQuery('SELECT indexLastDemand FROM libraryEmbeddingModels WHERE indexSelected=1 AND libraryID=?',$this->libraryID, $this->shard));
	}

	public function testTurnEndRetriesIndexingAfterPublicationAndEmptyDiscoveryCanFinish() {
		require_once 'mvc/Controller.inc.php';
		require_once __DIR__.'/../../../controllers/EmbeddingsController.php';
		$this->enroll();
		$controller = new class($this->libraryID) extends EmbeddingsController {
			public function __construct($id) { $this->objectLibraryID = $id; }
			public function body($body) { $this->body = json_encode($body,JSON_THROW_ON_ERROR); }
			protected function end() {}
		};
		$aws = Z_Core::$AWS;
		$attempts = 0;
		setTestAWSSDK($this->mockQueue(function ($command) use (&$attempts) {
			$this->assertFalse(Zotero_DB::transactionInProgress());
			$this->assertSame(['libraryID'=>$this->libraryID,'modelVersion'=>1],json_decode($command['MessageBody'],true));
			if (++$attempts === 1) throw new RuntimeException('Controlled send failure');
		}));
		Z_CONFIG::$SEMANTIC_INDEXING_QUEUE_URL = TEST_INDEXING_QUEUE_URL;
		ob_start();
		try {
			$candidate = ['itemKey'=>'ABCD2345','itemVersion'=>10,'expectedPublicationVersion'=>1,'inputHash'=>hash('sha256','fixture text'),'vector'=>[0,1,0]];
			$controller->body(['modelVersion'=>1,'import'=>['items'=>[$candidate]]]);
			$controller->process();
			$this->assertSame(0,$attempts);

			$candidate['itemKey'] = 'WXYZ2345';
			$candidate['expectedPublicationVersion'] = 2;
			$controller->body(['modelVersion'=>1,'import'=>['items'=>[$candidate]],'endOfTurn'=>true]);
			try { $controller->process(); $this->fail('Queue failure must leave the receipt retryable'); }
			catch (HTTPException $e) { $this->assertSame(503,$e->getCode()); }
			$controller->process(); // The replacement already committed. The replay must still wake indexing.
			$this->assertSame(2,$attempts);
			$this->assertEquals(4,Zotero_DB::valueQuery('SELECT embeddingsVersion FROM shardLibraries WHERE libraryID=?',$this->libraryID,$this->shard));

			ob_clean();
			$controller->body(['modelVersion'=>1,'next'=>['pendingAttachments'=>true,'limit'=>1]]);
			$controller->process();
			$this->assertSame([],json_decode(ob_get_contents(),true)['next']['items']);
			$this->assertSame(3,$attempts);
			Zotero_DB::query('UPDATE libraryEmbeddingModels SET indexEmbeddingsVersion=4 WHERE libraryID=? AND modelVersion=1',$this->libraryID,$this->shard);
			$controller->process();
			$this->assertSame(3,$attempts);
		}
		finally { ob_end_clean(); setTestAWSSDK($aws); }
	}

	public function testFinishingPreparationWakesAModelWithNoNewPublications() {
		$this->enroll();
		Zotero_DB::query('UPDATE libraryEmbeddingModels SET indexCacheID=MD5(RAND()) WHERE libraryID=? AND modelVersion=2',$this->libraryID,$this->shard);
		$aws = Z_Core::$AWS; $sent = [];
		setTestAWSSDK($this->mockQueue(function ($command) use (&$sent) { $sent[] = json_decode($command['MessageBody'],true); }));
		Z_CONFIG::$SEMANTIC_INDEXING_QUEUE_URL = TEST_INDEXING_QUEUE_URL;
		try {
			Zotero_SemanticSearch::finishProcessingTurn($this->libraryID,2);
			$this->assertSame([],$sent); // Model 1's publications do not wake model 2.
			Zotero_DB::query('UPDATE libraryEmbeddingModels SET indexTargetVersion=0 WHERE libraryID=? AND modelVersion=2',$this->libraryID,$this->shard);
			Zotero_SemanticSearch::finishProcessingTurn($this->libraryID,2);
			$this->assertSame([['libraryID'=>$this->libraryID,'modelVersion'=>2]],$sent);
		}
		finally { setTestAWSSDK($aws); }
	}

	public function testMissingRedisDoesNotSuppressAnIndexingHint() {
		$this->enroll();
		$aws=Z_Core::$AWS;
		$hosts=Z_CONFIG::$REDIS_HOSTS;
		$links=new ReflectionProperty(Z_Redis::class,'links');
		$links->setAccessible(true);
		$previous=$links->getValue();
		$mock=new \Aws\MockHandler([new \Aws\Result(['MessageId'=>'indexing'])]);
		try {
			$links->setValue([]);
			Z_CONFIG::$REDIS_HOSTS=[];
			Z_CONFIG::$SEMANTIC_INDEXING_QUEUE_URL = TEST_INDEXING_QUEUE_URL;
			setTestAWSSDK(new \Aws\Sdk(['region'=>'us-east-1','version'=>'latest','credentials'=>['key'=>'test','secret'=>'test'],'handler'=>$mock]));
			Zotero_SemanticSearch::requestIndexing($this->libraryID);
			$this->assertSame(['libraryID'=>$this->libraryID,'modelVersion'=>1],json_decode($mock->getLastCommand()['MessageBody'],true));
		}
		finally {
			setTestAWSSDK($aws);
			Z_CONFIG::$REDIS_HOSTS=$hosts;
			$links->setValue($previous);
		}
	}

}
