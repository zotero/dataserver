<?php

/**
 * Database tests for shared attachment results and their separate publication in each library.
 * Uses real storage bindings and simulated AWS responses to guard reuse, failure handling, and
 * invalidation without contacting cloud services.
 */

require_once 'include/bootstrap.inc.php';
require_once __DIR__ . '/../../../model/Error.inc.php';

class AttachmentEmbeddingsTest extends \PHPUnit\Framework\TestCase {
	private $libraries = [], $users = [], $items = [], $shard, $fileID, $sourceHash, $original = [], $originalModels, $aws, $mock;

	public function setUp(): void {
		require 'include/config.inc.php';
		$this->shard = Zotero_Shards::getByLibraryID(Zotero_Users::getLibraryIDFromUserID($config['userID']));
		foreach (['SEMANTIC_INDEXING_QUEUE_URL','SEMANTIC_PROCESSOR_QUEUE_URLS','S3_BUCKET_SDT','S3_BUCKET_EMBEDDINGS'] as $name) $this->original[$name] = Z_CONFIG::$$name;
		Z_CONFIG::$SEMANTIC_INDEXING_QUEUE_URL = '';
		Z_CONFIG::$SEMANTIC_PROCESSOR_QUEUE_URLS = TEST_GENERATION_QUEUES;
		$this->originalModels = Z_CONFIG::$EMBEDDING_MODELS;
		Z_CONFIG::$EMBEDDING_MODELS = [1 => ['modelId' => 'test/fixture', 'revision' => str_repeat('0',40), 'dimensions' => 3], 2 => ['modelId' => 'test/fixture', 'revision' => str_repeat('0',40), 'dimensions' => 3]];
		Z_CONFIG::$S3_BUCKET_SDT = 'sdt-test';
		Z_CONFIG::$S3_BUCKET_EMBEDDINGS = 'embeddings-test';
		for ($i = 0; $i < 2; $i++) {
			$lib = Zotero_Libraries::add('user', $this->shard); $this->libraries[] = $lib;
			$user = 1000000000 + $lib; $this->users[] = $user;
			Zotero_DB::query('INSERT INTO users (userID,libraryID,username) VALUES (?,?,?)', [$user, $lib, 'attachment-test-' . $lib]);
			Zotero_DB::query('UPDATE shardLibraries SET version=1 WHERE libraryID=?',$lib,$this->shard);
			Zotero_DB::query('INSERT INTO libraryEmbeddingModels (libraryID,modelVersion,clientLastDemand,generationPriority) VALUES (?,1,NOW(),2)',$lib, $this->shard);
			$id = Zotero_ID::get('items'); $this->items[] = $id;
			Zotero_DB::query("INSERT INTO items (itemID,libraryID,itemTypeID,`key`,version,dateAdded,dateModified,serverDateModified) VALUES (?,?,14,'ABCD2345',1,NOW(),NOW(),NOW())", [$id, $lib], $this->shard);
		}
		$pdf = 'attachment fixture ' . $this->libraries[0]; $md5 = md5($pdf); $this->sourceHash = $md5;
		Zotero_DB::query("INSERT INTO storageFiles (hash,filename,size,zip) VALUES (?,'fixture.pdf',?,0)", [$md5, strlen($pdf)]);
		$this->fileID = Zotero_DB::valueQuery("SELECT storageFileID FROM storageFiles WHERE hash=? AND filename='fixture.pdf' AND zip=0", $md5);
		foreach ($this->items as $id) {
			Zotero_DB::query("INSERT INTO itemAttachments (itemID,linkMode,mimeType,storageHash,path) VALUES (?,'IMPORTED_FILE','application/pdf',?,'storage:fixture.pdf')", [$id, $md5], $this->shard);
			Zotero_DB::query('INSERT INTO storageFileItems (storageFileID,itemID,mtime,size) VALUES (?,?,0,?)', [$this->fileID, $id, strlen($pdf)], $this->shard);
		}
		Zotero_DB::query("INSERT INTO sdtFiles (sourceHash,packVersion,schemaVersion,processorType,processorVersion,size) VALUES (?,1,'1.2.0',1,15,14)",$this->sourceHash);

		$this->aws = Z_Core::$AWS; $this->mock = new \Aws\MockHandler();
		setTestAWSSDK(new \Aws\Sdk(['region' => 'us-east-1', 'version' => 'latest', 'credentials' => ['key' => 'test','secret' => 'test'], 'handler' => $this->mock]));
	}

	public function tearDown(): void {
		Zotero_DB::rollback(true);
		Z_CONFIG::$SEMANTIC_INDEXING_QUEUE_URL = '';
		Zotero_SemanticSearch::flushRefreshes();
		setTestAWSSDK($this->aws);
		Z_CONFIG::$EMBEDDING_MODELS = $this->originalModels;
		foreach ($this->original as $name => $value) Z_CONFIG::$$name = $value;
		Zotero_DB::query('DELETE FROM attachmentEmbeddings WHERE sourceHash=?', $this->sourceHash);
		Zotero_DB::query('DELETE FROM sdtFiles WHERE sourceHash=?', $this->sourceHash);
		foreach ($this->libraries as $i => $lib) {
			Zotero_Items::unload($this->items[$i]);
			Zotero_DB::query('DELETE FROM users WHERE userID=?', $this->users[$i]);
			Zotero_DB::query('DELETE FROM settings WHERE libraryID=?', $lib, $this->shard);
			Zotero_DB::query('DELETE FROM shardLibraries WHERE libraryID=?', $lib, $this->shard);
			Zotero_DB::query('DELETE FROM libraries WHERE libraryID=?', $lib);
		}
		Zotero_DB::query('DELETE FROM storageFiles WHERE storageFileID=?', $this->fileID);
	}

	private function context($i = 0) { return (object) ['libraryID' => $this->libraries[$i], 'itemKey' => 'ABCD2345', 'modelVersion' => 1]; }
	private function head($i = 0) { return (int) Zotero_DB::valueQuery('SELECT embeddingsVersion FROM shardLibraries WHERE libraryID=?', $this->libraries[$i], $this->shard); }
	private function discover($i = 0) { return array_column($this->work($this->libraries[$i],1,false)['items'],'itemKey'); }
	private function candidate() {
		return (object) ['sourceHash'=>$this->sourceHash,'modelVersion'=>1];
	}
	// The producer supplies the stored byte count. Registration needs no S3 read.
	private function register($b,$bytes=7) {
		$b=clone $b;
		$b->bytes=$bytes;
		return Zotero_AttachmentEmbeddings::register($b);
	}

	private function sdtRequest() {
		return (object)['libraryID'=>$this->libraries[0],'itemKey'=>'ABCD2345'];
	}
	private function publishFailure($code,$i=0) {
		$source=Zotero_SdtFiles::getFileSource($this->libraries[$i],'ABCD2345')[0];
		return Zotero_ItemEmbeddings::importItems($this->libraries[$i],1,[(object)['itemKey'=>'ABCD2345',
			'sourceHash'=>$this->sourceHash,'itemVersion'=>$source['itemVersion'],'failureCode'=>$code]]);
	}

	private function adopt($i = 0) {
		return Zotero_ItemEmbeddings::importItems($this->libraries[$i], 1, [(object)['itemKey'=>'ABCD2345','sourceHash'=>$this->sourceHash]]);
	}

	// Shared availability alone must not grant access through another library or model.
	public function testDownloadRequiresCurrentPublishedSuccess() {
		$bytes = 5_000_000_000;
		$this->register($this->candidate(), $bytes);
		foreach ([0,1] as $i) {
			try { Zotero_AttachmentEmbeddings::getPublishedArtifact($this->libraries[$i],'ABCD2345',1); $this->fail('Unpublished artifacts cannot be downloaded'); }
			catch (HTTPException $e) { $this->assertSame(404,$e->getCode()); }
		}
		$this->adopt();
		$this->assertSame(['sourceHash'=>$this->sourceHash,'modelVersion'=>1,'bytes'=>$bytes],
			Zotero_AttachmentEmbeddings::getPublishedArtifact($this->libraries[0],'ABCD2345','1'));
		try { Zotero_AttachmentEmbeddings::getPublishedArtifact($this->libraries[0],'ABCD2345',2); $this->fail('Another model cannot satisfy the download'); }
		catch (HTTPException $e) { $this->assertSame(404,$e->getCode()); }
		Zotero_Storage::deleteFileItemInfo(Zotero_Items::get($this->libraries[0],$this->items[0]));
		$this->expectException(HTTPException::class); $this->expectExceptionCode(404);
		Zotero_AttachmentEmbeddings::getPublishedArtifact($this->libraries[0],'ABCD2345',1);
	}

	// Signing authorizes the item and performs no S3 read, processing request or publication.
	public function testDownloadSignsPublishedArtifactWithoutFetchingIt() {
		$this->register($this->candidate()); $this->adopt();
		require_once 'mvc/Controller.inc.php';
		require_once __DIR__.'/../../../controllers/EmbeddingsController.php';
		$permissions=$this->createMock(Zotero_Permissions::class);
		$permissions->expects($this->exactly(2))->method('canAccessObject')->willReturnOnConsecutiveCalls(true,false);
		$controller=new class($this->libraries[0],$permissions) extends EmbeddingsController {
			public function __construct($libraryID,$permissions) {
				$this->objectLibraryID=$libraryID; $this->objectKey='ABCD2345'; $this->permissions=$permissions;
			}
			protected function redirect($url,$httpCode=302) { throw new RuntimeException($url,$httpCode); }
		};
		$params=$_GET;
		$_GET=['modelVersion'=>'1'];
		try {
			try { $controller->download(); $this->fail('Artifact delivery must redirect'); }
			catch (RuntimeException $e) {
				$this->assertSame(302,$e->getCode());
				$url=parse_url($e->getMessage());
				$this->assertSame('https',$url['scheme']);
				$this->assertSame('embeddings-test.s3.amazonaws.com',$url['host']);
				$this->assertSame('/1/'.$this->sourceHash,$url['path']);
				parse_str($url['query'],$query);
				$this->assertSame('60',$query['X-Amz-Expires']);
				$this->assertSame('private, no-store',$query['response-cache-control']);
				$this->assertArrayNotHasKey('response-content-type',$query); // Preserve stored NDJSON/gzip headers.
				$this->assertArrayNotHasKey('response-content-encoding',$query);
			}
			$this->assertNull($this->mock->getLastCommand());
			$this->assertSame(1,$this->head());
			$this->expectException(HTTPException::class); $this->expectExceptionCode(404);
			$controller->download();
		}
		finally { $_GET=$params; }
	}

	public function testIndexingDescriptorsUseRegisteredArtifactsWithoutS3Access() {
		$this->register($this->candidate()); $this->adopt();
		$registration=$this->mock->getLastCommand();
		$models = Z_CONFIG::$EMBEDDING_MODELS;
		Z_CONFIG::$EMBEDDING_MODELS = [1 => $models[1]];
		Zotero_DB::query('UPDATE libraryEmbeddingModels SET indexSelected=1,indexCacheID=MD5(RAND()),indexLastDemand=NOW() WHERE libraryID=? AND modelVersion=1',$this->libraries[0], $this->shard);
		try {
			Zotero_ItemEmbeddings::validateModelConfig();
			Zotero_SemanticSearch::validateIndexingConfig();
			$read = fn() => Zotero_SemanticSearch::indexing($this->libraries[0],(object)['modelVersion'=>1,'limit'=>1,'maxResponseBytes'=>4194304]);
			Zotero_DB::query("INSERT INTO sdtFiles (sourceHash,packVersion,schemaVersion,processorType,processorVersion,size) VALUES (?,1,'1.2.0',1,14,20),(?,1,'9.0.0',1,99,20)", [$this->sourceHash,$this->sourceHash]);
			$page = $read();
			$this->assertSame("{$this->sourceHash}/1/9.0.0/1/99.sdt",$page['items'][0]['sdtKey']);
			$this->assertSame(['bytes'=>7],$page['items'][0]['artifact']);
			Zotero_DB::query('UPDATE sdtFiles SET size=NULL,failureCode=1 WHERE sourceHash=? AND processorVersion IN (15,99)',$this->sourceHash);
			$this->assertSame("{$this->sourceHash}/1/1.2.0/1/14.sdt",$read()['items'][0]['sdtKey']);
			Zotero_DB::query('DELETE FROM sdtFiles WHERE sourceHash=? AND processorVersion=14',$this->sourceHash);
			try { $read(); $this->fail('Absence of a successful extraction must block acknowledgement'); }
			catch (HTTPException $e) { $this->assertSame(503,$e->getCode()); }
			$this->assertSame($registration,$this->mock->getLastCommand());
			$this->assertFalse(Zotero_DB::transactionInProgress());
		}
		finally { Z_CONFIG::$EMBEDDING_MODELS=$models; }
	}

	public function testSharedRegistrationAndIndependentLibraryAdoption() {
		$this->assertSame(['ABCD2345'], $this->discover()); // Ready SDT still needs embeddings.
		$this->assertSame(['status'=>'registered'],$this->register($this->candidate(),9));
		$first = Zotero_AttachmentEmbeddings::lookup($this->context());
		$this->assertSame(['status'=>'ready','sourceHash'=>$this->sourceHash],$first);
		$this->assertNull($this->mock->getLastCommand()); // Registration trusts the producer without S3 calls.
		$this->assertSame(0, $this->head()); $this->assertSame(0, $this->head(1));
		$this->assertSame(['status'=>'registered'],$this->register($this->candidate(),11));
		$this->assertSame(9,(int)Zotero_DB::valueQuery('SELECT size FROM attachmentEmbeddings WHERE sourceHash=?',$this->sourceHash));
		$this->assertIsInt($this->adopt());
		$this->assertNull($this->adopt());
		$this->assertSame(1, $this->head()); $this->assertSame(0, $this->head(1));
		$feed=Zotero_ItemEmbeddings::getChanges($this->libraries[0],['modelVersion'=>1]);
		$this->assertSame(['kind'=>'attachment','itemKey'=>'ABCD2345','embeddingsVersion'=>1,
			'sourceHash'=>$this->sourceHash,'hasChunks'=>true],$feed['items'][0]);
		Zotero_DB::query('DELETE FROM sdtFiles WHERE sourceHash=?',$this->sourceHash);
		$this->assertSame(['ABCD2345'],array_column($this->work($this->libraries[1],1,false)['items'],'itemKey'));
		$this->assertSame([], $this->discover()); $this->assertSame(['ABCD2345'], $this->discover(1));
		$second = Zotero_AttachmentEmbeddings::lookup($this->context(1));
		$this->assertSame($first,$second);
		$this->assertIsInt($this->adopt(1));
		$this->assertSame(1, $this->head(1));
		$this->assertSame(1, (int) Zotero_DB::valueQuery('SELECT COUNT(*) FROM attachmentEmbeddings WHERE sourceHash=?', $this->sourceHash));
	}
	public function testFeedAndIndexingRangesAcrossBothItemFamilies() {
		Zotero_DB::query('UPDATE storageFiles SET zip=1 WHERE storageFileID=?', $this->fileID);
		$this->register($this->candidate());
		$regular=Zotero_ID::get('items');
		$attachment=Zotero_ID::get('items');
		$library=$this->libraries[0];
		Zotero_DB::query("INSERT INTO items (itemID,libraryID,itemTypeID,`key`,version,dateAdded,dateModified,serverDateModified) VALUES (?,?,2,'WXYZ2345',1,NOW(),NOW(),NOW()),(?,?,14,'EFGH2345',1,NOW(),NOW(),NOW())",[$regular,$library,$attachment,$library],$this->shard);
		Zotero_DB::query("INSERT INTO itemData (itemID,fieldID,value,itemDataValueHash) VALUES (?,110,'Regular title',MD5('Regular title'))",$regular,$this->shard);
		Zotero_DB::query("INSERT INTO itemAttachments (itemID,linkMode,mimeType,storageHash,path) SELECT ?,linkMode,mimeType,storageHash,path FROM itemAttachments WHERE itemID=?",[$attachment,$this->items[0]],$this->shard);
		Zotero_DB::query('INSERT INTO storageFileItems SELECT storageFileID,?,mtime,size FROM storageFileItems WHERE itemID=?',[$attachment,$this->items[0]],$this->shard);
		Zotero_ItemEmbeddings::importItems($library,1,[(object)['itemKey'=>'WXYZ2345','itemVersion'=>1,'inputHash'=>hash('sha256','fixture text'),'vector'=>[1,0,0]],
			(object)['itemKey'=>'ABCD2345','sourceHash'=>$this->sourceHash],(object)['itemKey'=>'EFGH2345','sourceHash'=>$this->sourceHash]]);
		$feed = Zotero_ItemEmbeddings::getChanges($library, ['modelVersion'=>1]);
		$this->assertSame(['WXYZ2345', 'ABCD2345', 'EFGH2345'], array_column($feed['items'], 'itemKey'));
		Zotero_DB::query('UPDATE libraryEmbeddingModels SET indexSelected=1,indexCacheID=MD5(RAND()),indexLastDemand=NOW() WHERE libraryID=? AND modelVersion=1',$library, $this->shard);
		$first=Zotero_SemanticSearch::indexing($library,(object)['modelVersion'=>1,'limit'=>2,'maxResponseBytes'=>4194304]);
		$this->assertSame(['item','attachment'],array_column($first['items'],'kind'));
		$this->assertNotNull($first['acknowledgement']);
		$this->assertSame([1,2],array_column($first['items'],'publicationVersion'));
		$all=Zotero_SemanticSearch::indexing($library,(object)['modelVersion'=>1,'limit'=>25,'maxResponseBytes'=>4194304]);
		$this->assertSame(['item','attachment','attachment'],array_column($all['items'],'kind'));
		$last=Zotero_SemanticSearch::indexing($library,(object)['modelVersion'=>1,'limit'=>2,'maxResponseBytes'=>4194304,'acknowledgement'=>$first['acknowledgement']]);
		$this->assertSame(['EFGH2345'],array_column($last['items'],'itemKey'));
		$this->assertSame(2,$last['acknowledgement']->from);
		$done=Zotero_SemanticSearch::indexing($library,(object)['modelVersion'=>1,'limit'=>2,'maxResponseBytes'=>4194304,'acknowledgement'=>$last['acknowledgement']]);
		$this->assertNull($done['acknowledgement']);
	}

	public function testFilteredEmptyRangeAdvancesToLaterPublishedResults() {
		$this->register($this->candidate()); $this->adopt();
		$id=Zotero_ID::get('items'); $library=$this->libraries[0];
		Zotero_DB::query("INSERT INTO items (itemID,libraryID,itemTypeID,`key`,version,dateAdded,dateModified,serverDateModified) VALUES (?,?,2,'WXYZ2345',1,NOW(),NOW(),NOW())",[$id,$library],$this->shard);
		Zotero_ItemEmbeddings::importItems($library,1,[(object)['itemKey'=>'WXYZ2345','itemVersion'=>1,'inputHash'=>hash('sha256','fixture text'),'vector'=>[1,0,0]]]);
		// Simulate a retained binding that current source eligibility must filter out.
		Zotero_DB::query("UPDATE itemAttachments SET linkMode='LINKED_FILE' WHERE itemID=?",$this->items[0],$this->shard);
		$first=Zotero_ItemEmbeddings::getChanges($library,['modelVersion'=>1,'limit'=>1]);
		$this->assertSame([],$first['items']); $this->assertSame(1,$first['nextSince']);
		$last=Zotero_ItemEmbeddings::getChanges($library,['modelVersion'=>1,'limit'=>1,
			'sinceEmbeddingsVersion'=>$first['nextSince'],'untilEmbeddingsVersion'=>$first['embeddingsVersion']]);
		$this->assertSame(['WXYZ2345'],array_column($last['items'],'itemKey'));
		$this->assertNull($last['nextSince']);

		Zotero_DB::query('UPDATE libraryEmbeddingModels SET indexSelected=1,indexCacheID=MD5(RAND()),indexLastDemand=NOW() WHERE libraryID=? AND modelVersion=1',$library, $this->shard);
		$first=Zotero_SemanticSearch::indexing($library,(object)['modelVersion'=>1,'limit'=>1,'maxResponseBytes'=>4194304]);
		$this->assertSame([],$first['items']);
		$this->assertNotNull($first['acknowledgement']);
		$last=Zotero_SemanticSearch::indexing($library,(object)['modelVersion'=>1,'limit'=>1,'maxResponseBytes'=>4194304,
			'acknowledgement'=>$first['acknowledgement']]);
		$this->assertSame(1,$last['acknowledgement']->from);
		$this->assertSame(['WXYZ2345'],array_column($last['items'],'itemKey'));
	}
	// Empty completion is durable, publishable and distinct from a missing shared result.
	public function testEmptyCompletionIsReusedAndPublishedWithoutAnArtifact() {
		$this->assertSame(['status'=>'missing','sourceHash'=>$this->sourceHash,'itemVersion'=>1],Zotero_AttachmentEmbeddings::lookup($this->context()));
		$this->assertSame(['status'=>'registered'],$this->register($this->candidate(),null));
		$empty=['status'=>'ready','sourceHash'=>$this->sourceHash];
		$this->assertSame($empty,Zotero_AttachmentEmbeddings::lookup($this->context()));
		$this->register($this->candidate(),7); // First completion wins, including an empty one.
		$this->assertSame($empty,Zotero_AttachmentEmbeddings::lookup($this->context()));
		$this->assertIsInt($this->adopt());
		$this->assertNull($this->adopt());
		$this->assertSame(1,$this->head());
		$this->assertSame([],$this->discover());
		$feed=Zotero_ItemEmbeddings::getChanges($this->libraries[0],['modelVersion'=>1]);
		$this->assertSame(['kind'=>'attachment','itemKey'=>'ABCD2345','embeddingsVersion'=>1,
			'sourceHash'=>$this->sourceHash,'hasChunks'=>false],$feed['items'][0]);
		$this->assertNull(Zotero_AttachmentEmbeddings::getPublishedArtifact($this->libraries[0],'ABCD2345',1));
		Zotero_DB::query('UPDATE libraryEmbeddingModels SET indexSelected=1,indexCacheID=MD5(RAND()),indexLastDemand=NOW() WHERE libraryID=? AND modelVersion=1',$this->libraries[0], $this->shard);
		$page=Zotero_SemanticSearch::indexing($this->libraries[0],(object)['modelVersion'=>1,'limit'=>1,'maxResponseBytes'=>4194304]);
		$this->assertNull($page['items'][0]['artifact']);
		$this->assertArrayNotHasKey('sdtKey',$page['items'][0]);
		$this->assertNotNull($page['acknowledgement']);
	}

	// NULL is explicit completion; zero bytes and omitted completion fields remain malformed.
	public function testRegistrationRejectsMalformedHashesAndInvalidCompletion() {
		$invalid = [
			$this->candidate(),
			(object) ['sourceHash' => $this->sourceHash, 'modelVersion' => 1, 'bytes' => null, 'failureCode' => 255],
		];
		foreach ([null, '../source', str_repeat('A', 32)] as $sourceHash) {
			$invalid[] = (object) ['sourceHash' => $sourceHash, 'modelVersion' => 1, 'bytes' => 7];
		}
		foreach ([0, -1, 1.5, '7'] as $bytes) {
			$invalid[] = (object) ['sourceHash' => $this->sourceHash, 'modelVersion' => 1, 'bytes' => $bytes];
		}
		foreach ($invalid as $body) {
			try {
				Zotero_AttachmentEmbeddings::register($body);
				$this->fail('Accepted invalid registration: ' . json_encode($body));
			}
			catch (HTTPException $e) {
				$this->assertSame(400, $e->getCode());
			}
		}
	}

	private function upload($itemID, $commit = true) {
		$lib = $this->libraries[0];
		$item = Zotero_Items::get($lib,$itemID);
		$info = new Zotero_StorageFileInfo();
		$info->hash = $this->sourceHash;
		$info->filename = 'fixture.pdf';
		$info->size = strlen('attachment fixture ' . $lib);
		$info->mtime = 1700000000000;
		// ItemsController loads the link mode before the upload transaction.
		$this->assertTrue($item->isStoredFileAttachment());
		Zotero_DB::beginTransaction();
		$wakeups = Zotero_Storage::updateFileItemInfo($item,$this->fileID,$info);
		if (!$commit) {
			Zotero_DB::rollback();
			return;
		}
		Zotero_DB::commit();
		Zotero_LibraryEmbeddingModels::notifyUpload($lib,$wakeups);
	}

	private function pending($limit = 100, $afterItemID = null) {
		$body = (object)['pendingAttachments'=>true,'limit'=>$limit];
		if ($afterItemID !== null) $body->afterItemID = $afterItemID;
		Zotero_ItemEmbeddings::validateDiscoveryRequest($body);
		return Zotero_ItemEmbeddings::getItemsToProcess($this->libraries[0],1,$body)['items'];
	}

	public function testLateUploadSurvivesInactivityAndMissedGenerationHint() {
		$lib = $this->libraries[0];
		$id = $this->items[0];
		Zotero_DB::query('DELETE FROM storageFileItems WHERE itemID=?',$id,$this->shard);
		Zotero_DB::query('UPDATE itemAttachments SET storageModTime=1700000000000 WHERE itemID=?',$id,$this->shard);
		Zotero_DB::query('UPDATE libraryEmbeddingModels SET clientLastDemand=NOW()-INTERVAL 100 DAY,
			indexSelected=1,indexCacheID=MD5(RAND()),indexLastDemand=NOW()-INTERVAL 100 DAY,
			coveredLibraryVersion=1,generationPriority=1 WHERE libraryID=?',$lib,$this->shard);
		$this->upload($id,false);
		$this->assertSame([], $this->pending());
		$this->upload($id);
		$this->assertNull($this->mock->getLastCommand());
		$this->assertEquals(1,Zotero_DB::valueQuery('SELECT version FROM items WHERE itemID=?',$id,$this->shard));
		$this->assertSame(['ABCD2345'],array_column($this->pending(),'itemKey'));
		$this->assertSame(['ABCD2345'],$this->discover());
		$this->assertSame(0,$this->head());
		$this->assertSame([],Zotero_ItemEmbeddings::getChanges($lib,['modelVersion'=>1])['items']);

		// A shared artifact grants no download until this library publishes the binding.
		$this->register($this->candidate());
		try { Zotero_AttachmentEmbeddings::getPublishedArtifact($lib,'ABCD2345',1); $this->fail('Unpublished download'); }
		catch (HTTPException $e) { $this->assertSame(404,$e->getCode()); }

		// A separate metadata pass already reached the library head, without seeing the old attachment.
		$head = (int)Zotero_Libraries::getUpdatedVersion($lib);
		Zotero_DB::query('UPDATE libraryEmbeddingModels SET coveredLibraryVersion=? WHERE libraryID=?',[$head,$lib],$this->shard);
		$this->mock->append(new RuntimeException('Queue unavailable'),new \Aws\Result(['MessageId'=>'retry']));
		Zotero_LibraryEmbeddingModels::request($lib,1);
		Zotero_LibraryEmbeddingModels::request($lib,1);
		$this->assertCount(0,$this->mock);
		$command = $this->mock->getLastCommand();
		$this->assertSame(TEST_LIVE_QUEUE_URL,$command['QueueUrl']);
		$this->assertSame(['libraryID'=>$lib,'modelVersion'=>1,'sinceVersion'=>$head,'upperVersion'=>$head],
			json_decode($command['MessageBody'],true));
		$this->assertSame(1,$this->adopt());
		$this->upload($id);
		$this->assertSame([],$this->pending());
		$this->assertSame(1,$this->head());
	}

	public function testUploadTracksRetainedModelMissingFromLocalConfig() {
		$models = Z_CONFIG::$EMBEDDING_MODELS;
		$id = $this->items[0];
		foreach ([[2=>$models[2]], []] as $localModels) {
			Zotero_Storage::deleteFileItemInfo(Zotero_Items::get($this->libraries[0],$id));
			Z_CONFIG::$EMBEDDING_MODELS = $localModels;
			$this->upload($id);
			Z_CONFIG::$EMBEDDING_MODELS = $models;
			$this->assertSame(['ABCD2345'],array_column($this->pending(),'itemKey'));
		}
	}

	public function testUploadBurstWakesSearchOnceAndRechecksOlderItemsAfterPublication() {
		$lib = $this->libraries[0];
		Zotero_DB::query('UPDATE libraryEmbeddingModels SET indexSelected=1,indexCacheID=MD5(RAND()),
			indexLastDemand=NOW(),generationPriority=1,coveredLibraryVersion=1 WHERE libraryID=?',$lib,$this->shard);
		Zotero_DB::query('INSERT INTO libraryEmbeddingModels (libraryID,modelVersion,clientLastDemand,generationPriority)
			VALUES (?,2,NOW(),3)',$lib,$this->shard);
		$this->mock->append(new \Aws\Result(['MessageId'=>'first']),new \Aws\Result(['MessageId'=>'next-burst']));
		$keys = [$this->items[0]=>'ABCD2345'];
		foreach (['FILE2345','FILE2346'] as $key) {
			$id = Zotero_ID::get('items');
			$keys[$id] = $key;
			Zotero_DB::query('INSERT INTO items (itemID,libraryID,itemTypeID,`key`,version) VALUES (?,?,14,?,1)',[$id,$lib,$key],$this->shard);
			Zotero_DB::query("INSERT INTO itemAttachments (itemID,linkMode,mimeType,path) VALUES (?,'IMPORTED_FILE','application/pdf','storage:fixture.pdf')",$id,$this->shard);
		}
		ksort($keys);
		[$older,$first,$second] = array_keys($keys);
		foreach ([$first,$second] as $id) {
			$this->upload($id);
			Zotero_Items::unload($id);
		}
		$this->assertCount(1,$this->mock);
		$command = $this->mock->getLastCommand();
		$this->assertSame(TEST_LIVE_QUEUE_URL,$command['QueueUrl']);
		$hint = json_decode($command['MessageBody'],true);
		$this->assertArrayNotHasKey('itemKeys',$hint);
		$this->assertGreaterThan(0,$hint['sinceVersion']);
		$this->assertSame([$keys[$first],$keys[$second]],array_column($this->pending(2),'itemKey'));
		$batch = $this->pending(1);
		$this->assertSame([['itemID'=>(string)$first,'itemKey'=>$keys[$first]]],$batch);
		$this->register($this->candidate());
		$publish = fn($key) => Zotero_ItemEmbeddings::importItems($lib,1,[(object)['itemKey'=>$key,'sourceHash'=>$this->sourceHash]]);
		// A retryable error on the first PDF must not prevent publishing the second.
		$failedID = $batch[0]['itemID'];
		$this->assertSame([$keys[$second]],array_column($this->pending(1,$failedID),'itemKey'));
		$publish($keys[$second]);
		$this->assertSame([], $this->pending(1,$failedID));
		$this->assertSame($batch, $this->pending()); // Redelivery retries the skipped PDF.
		// An older attachment arrives while the worker processes the remaining batch.
		$this->upload($older);
		Zotero_Items::unload($older);
		$this->assertCount(1,$this->mock);
		$publish($keys[$first]);
		$this->assertSame([$keys[$older]],array_column($this->pending(),'itemKey'));
		$publish($keys[$older]);
		$this->assertSame([],$this->pending());
		$this->assertEquals(3,Zotero_DB::valueQuery('SELECT COUNT(*) FROM itemAttachmentEmbeddings
			WHERE libraryID=? AND modelVersion=2 AND embeddingsVersion IS NULL',$lib,$this->shard));
		// A retained desktop-only model never woke, and purge removes its pending rows.
		Zotero_DB::query('UPDATE libraryEmbeddingModels SET clientLastDemand=NULL WHERE libraryID=? AND modelVersion=2',$lib,$this->shard);
		$this->assertSame(3,Zotero_LibraryEmbeddingModels::purge($this->shard,[$lib-1,0],4)['deleted']);
		$this->assertArrayNotHasKey(2,Zotero_LibraryEmbeddingModels::rows($lib,$this->shard));
		$this->upload($this->items[0]);
		$this->assertCount(1,$this->mock);
		$this->assertSame(3,$this->head());
		// The next burst needs its own hint, even if no metadata changed.
		Zotero_Storage::deleteFileItemInfo(Zotero_Items::get($lib,$this->items[0]));
		$this->upload($this->items[0]);
		$this->assertCount(0,$this->mock);
		$this->assertSame(['ABCD2345'],array_column($this->pending(),'itemKey'));
	}

	public function testVersionedReplacementsWakeSearchWhileAnotherUploadIsPending() {
		$lib = $this->libraries[0];
		$other = Zotero_ID::get('items');
		Zotero_DB::query("INSERT INTO items (itemID,libraryID,itemTypeID,`key`,version) VALUES (?,?,14,'FILE2345',1)",[$other,$lib],$this->shard);
		Zotero_DB::query("INSERT INTO itemAttachments (itemID,linkMode,mimeType,path) VALUES (?,'IMPORTED_FILE','application/pdf','storage:fixture.pdf')",$other,$this->shard);
		$this->upload($other);
		Zotero_Items::unload($other);
		Zotero_DB::query('UPDATE libraryEmbeddingModels SET indexSelected=1,indexCacheID=MD5(RAND()),
			indexLastDemand=NOW(),generationPriority=1 WHERE libraryID=?',$lib,$this->shard);

		$item = Zotero_Items::get($lib,$this->items[0]);
		$info = new Zotero_StorageFileInfo();
		$info->hash = md5("replacement $lib");
		$info->filename = 'fixture.pdf';
		$info->size = 100;
		$info->mtime = 1700000000000;
		$fileID = Zotero_Storage::addFile($info);
		try {
			// First replace the file, then change only its MIME type.
			foreach ([null,'application/octet-stream'] as $type) {
				$info->contentType = $type;
				$since = (int)Zotero_Libraries::getUpdatedVersion($lib);
				Zotero_DB::query('UPDATE libraryEmbeddingModels SET coveredLibraryVersion=? WHERE libraryID=?',[$since,$lib],$this->shard);
				$this->assertSame([1=>1],Zotero_Storage::updateFileItemInfo($item,$fileID,$info));
				$this->assertSame(['FILE2345'],array_column($this->pending(),'itemKey'));
				$page = Zotero_ItemEmbeddings::getItemsToProcess($lib,1,(object)[
					'sinceVersion'=>$since,'upperVersion'=>$since+1,'regularItems'=>true,
					'maxItems'=>10,'scanLimit'=>10,'maxResponseBytes'=>65536]);
				$this->assertSame(['ABCD2345'],array_column($page['items'],'itemKey'));
			}
		}
		finally {
			Zotero_Storage::deleteFileItemInfo($item);
			Zotero_DB::query('DELETE FROM storageFiles WHERE storageFileID=?',$fileID);
		}
	}

	public function testUploadSkipsEmbeddedImagesAndLibrariesWithoutModels() {
		$id = $this->items[0];
		Zotero_DB::query("UPDATE itemAttachments SET linkMode='EMBEDDED_IMAGE' WHERE itemID=?",$id,$this->shard);
		$this->upload($id);
		$this->assertSame([],$this->pending());
		Zotero_Items::unload($id);
		Zotero_DB::query("UPDATE itemAttachments SET linkMode='IMPORTED_FILE' WHERE itemID=?",$id,$this->shard);
		Zotero_DB::query('DELETE FROM libraryEmbeddingModels WHERE libraryID=?',$this->libraries[0],$this->shard);
		$this->upload($id);
		$this->assertEquals(0,Zotero_DB::valueQuery('SELECT COUNT(*) FROM itemAttachmentEmbeddings WHERE itemID=?',$id,$this->shard));
	}

	public function testLookupRequiresModelAndCurrentLease() {
		$this->register($this->candidate());
		$this->assertSame('ready',Zotero_AttachmentEmbeddings::lookup($this->context())['status']);
		foreach ([null,'1'] as $model) {
			$context=$this->context();
			if ($model===null) unset($context->modelVersion); else $context->modelVersion=$model;
			try { Zotero_AttachmentEmbeddings::lookup($context); $this->fail('Lookup requires an integer model'); }
			catch (HTTPException $e) { $this->assertSame(400,$e->getCode()); }
		}

		Zotero_DB::query('UPDATE libraryEmbeddingModels SET clientLastDemand=FROM_UNIXTIME(?) WHERE libraryID=?',
			[time()-Z_CONFIG::$EMBEDDING_SQL_RETENTION_SECONDS-1,$this->libraries[0]], $this->shard);
		$this->assertSame(['status'=>'discarded'],Zotero_AttachmentEmbeddings::lookup($this->context()));
	}

	// Shared completed output can outlive its origin while adoption remains source- and lease-bound.
	public function testSharedRegistrationSurvivesSourceChangesAndLeaseExpiry() {
		Zotero_DB::beginTransaction(); Zotero_Libraries::updateVersionAndTimestamp($this->libraries[0]);
		$item=Zotero_Items::get($this->libraries[0],$this->items[0]);
		$item->attachmentStorageHash=str_repeat('0',32); $item->save(); Zotero_DB::commit();
		$this->assertSame(['status'=>'registered'],$this->register($this->candidate()));
		$this->assertNull($this->adopt());
		foreach ($this->libraries as $library) {
			Zotero_DB::query('UPDATE libraryEmbeddingModels SET clientLastDemand=FROM_UNIXTIME(?) WHERE libraryID=?',
				[time()-Z_CONFIG::$EMBEDDING_SQL_RETENTION_SECONDS-1,$library], $this->shard);
		}
		$this->register($this->candidate(),null);
		$this->assertSame(7,(int)Zotero_DB::valueQuery('SELECT size FROM attachmentEmbeddings WHERE sourceHash=?',$this->sourceHash));
		$this->assertSame(0,$this->head()); $this->assertSame(0,$this->head(1));
		$this->assertNull($this->adopt(1));
		$this->assertSame(['status'=>'discarded'],Zotero_AttachmentEmbeddings::lookup($this->context(1)));
	}

	public function testRegisteredEmbeddingsAreAdoptedOnlyForCurrentSourceBindings() {
		$this->assertSame(['status'=>'registered'],$this->register($this->candidate()));
		$this->assertNull($this->mock->getLastCommand());
		$ready = Zotero_AttachmentEmbeddings::lookup($this->context());
		$this->assertSame('ready',$ready['status']);
		try {
			Zotero_ItemEmbeddings::importItems($this->libraries[0],1,[(object)['itemKey'=>'ABCD2345','sourceHash'=>$this->sourceHash,'expectedPublicationVersion'=>1]]);
			$this->fail('Attachment publication replacement is not supported');
		}
		catch (HTTPException $e) { $this->assertSame(400,$e->getCode()); }
		$queue = Z_CONFIG::$SEMANTIC_PROCESSOR_QUEUE_URLS;
		try {
			Z_CONFIG::$SEMANTIC_PROCESSOR_QUEUE_URLS = [];
			Zotero_ItemEmbeddings::validateModelConfig();
			$this->assertFalse(Zotero_DB::transactionInProgress());
			$this->assertSame(0,$this->head());
			$this->assertSame($ready,Zotero_AttachmentEmbeddings::lookup($this->context()));
			$this->assertIsInt($this->adopt());
		}
		finally { Z_CONFIG::$SEMANTIC_PROCESSOR_QUEUE_URLS = $queue; }
		$item = Zotero_Items::get($this->libraries[0], $this->items[0]);
		// Leftover attachment data must not authorize a late result after a type change.
		Zotero_DB::query('UPDATE items SET itemTypeID=2 WHERE itemID=?',$item->id,$this->shard);
		$this->assertNull($this->adopt());
		Zotero_DB::query('UPDATE items SET itemTypeID=14 WHERE itemID=?',$item->id,$this->shard);
		Zotero_DB::beginTransaction(); Zotero_Libraries::updateVersionAndTimestamp($this->libraries[0]);
		$item->attachmentStorageHash = str_repeat('0', 32); $item->save(); Zotero_DB::commit();
		$this->assertSame(0,(int)Zotero_DB::valueQuery('SELECT COUNT(*) FROM itemAttachmentEmbeddings WHERE itemID=?',$item->id,$this->shard));
		$this->assertNull($this->adopt());
	}

	public function testFeedRetriesPageWhenPublishedAttachmentFileIsUnavailable() {
		$this->register($this->candidate());
		$this->adopt();
		$page = ['modelVersion'=>1, 'sinceEmbeddingsVersion'=>0, 'untilEmbeddingsVersion'=>$this->head()];

		// The shard publication can be visible before its storageFiles row on master.
		Zotero_DB::beginTransaction();
		try {
			Zotero_DB::query('DELETE FROM storageFiles WHERE storageFileID=?', $this->fileID);
			Zotero_ItemEmbeddings::getChanges($this->libraries[0], $page);
			$this->fail('The feed skipped a published attachment');
		}
		catch (HTTPException $e) {
			$this->assertSame(503, $e->getCode());
		}
		finally {
			Zotero_DB::rollback();
		}

		$retry = Zotero_ItemEmbeddings::getChanges($this->libraries[0], $page);
		$this->assertSame([$this->sourceHash], array_column($retry['items'], 'sourceHash'));
	}

	public function testMissingPublishedArtifactsFailClosedOnlyForCurrentEligibleBindings() {
		$this->register($this->candidate()); $this->adopt();
		$models=Z_CONFIG::$EMBEDDING_MODELS;
		Z_CONFIG::$EMBEDDING_MODELS=[1=>$models[1]];
		Zotero_DB::query('UPDATE libraryEmbeddingModels SET indexSelected=1,indexCacheID=MD5(RAND()),indexLastDemand=NOW() WHERE libraryID=? AND modelVersion=1',$this->libraries[0], $this->shard);
		$hit=['kind'=>'chunk','libraryID'=>$this->libraries[0],'modelVersion'=>1,'publicationVersion'=>$this->head(),
			'itemKey'=>'ABCD2345','sourceHash'=>$this->sourceHash,'chunkID'=>'1','text'=>'Cached chunk','anchor'=>[]];
		try {
			Zotero_DB::query('DELETE FROM attachmentEmbeddings WHERE sourceHash=?',$this->sourceHash);
			// Another model's artifact must not satisfy the published model-1 reference.
			Zotero_DB::query('INSERT INTO attachmentEmbeddings (sourceHash,modelVersion,size) VALUES (?,2,11)',$this->sourceHash);
			$this->assertCount(1,Zotero_SemanticSearch::validateHits($this->libraries[0],1,[$hit]));
			$this->assertSame([],Zotero_SemanticSearch::validateHits($this->libraries[0],1,[array_replace($hit,['publicationVersion'=>$this->head()+1])]));
			// Cached hits can still match their file binding. Delivery and indexing need the missing registry row.
			foreach ([fn() => Zotero_ItemEmbeddings::getChanges($this->libraries[0],['modelVersion'=>1]),
				fn() => Zotero_AttachmentEmbeddings::getPublishedArtifact($this->libraries[0],'ABCD2345',1),
				fn() => Zotero_SemanticSearch::indexing($this->libraries[0],(object)['modelVersion'=>1,'limit'=>1,'maxResponseBytes'=>4194304])] as $read) {
				try { $read(); $this->fail('A missing published artifact must not be skipped'); }
				catch (HTTPException $e) { $this->assertSame(503,$e->getCode()); }
			}
			Zotero_DB::beginTransaction(); Zotero_Libraries::updateVersionAndTimestamp($this->libraries[0]);
			$item=Zotero_Items::get($this->libraries[0],$this->items[0]); $item->attachmentMIMEType='text/plain'; $item->save(); Zotero_DB::commit();
			$this->assertSame([],Zotero_ItemEmbeddings::getChanges($this->libraries[0],['modelVersion'=>1])['items']);
			$this->assertSame([],Zotero_SemanticSearch::validateHits($this->libraries[0],1,[$hit]));
		}
		finally {
			Zotero_DB::query('UPDATE storageFiles SET zip=0 WHERE storageFileID=?',$this->fileID);
			Z_CONFIG::$EMBEDDING_MODELS=$models;
		}
	}

	// A successful adoption uses the current file hash to find the registered result.
	public function testImportChecksCurrentBindingsAndIgnoresUnusedReferenceFields() {
		$this->register($this->candidate());
		$item=['itemKey'=>'ABCD2345','sourceHash'=>$this->sourceHash];
		foreach ([['sourceHash'=>null],['sourceHash'=>str_repeat('A',32)]] as $change) {
			$result=Zotero_ItemEmbeddings::importItems($this->libraries[0],1,[(object)array_merge($item,$change)]);
			$this->assertNull($result);
		}
		$this->assertSame(0,$this->head());
		$item['vector']=[1,0,0]; $item['itemVersion']=999;
		$result=Zotero_ItemEmbeddings::importItems($this->libraries[0],1,[(object)$item]);
		$this->assertIsInt($result);
		$this->assertSame(1,$this->head());
		$this->assertNull(Zotero_DB::valueQuery('SELECT failureCode FROM itemAttachmentEmbeddings WHERE itemID=?',$this->items[0],$this->shard));
	}

	// PHP handles arbitrary positive byte codes without assigning them meanings.
	public function testOpaqueFailureReplayAndTransitionToEmptySuccess() {
		foreach ([0,-1,256,1.5,'1',null] as $code) {
			try { $this->publishFailure($code); $this->fail('Failure code must be a positive byte integer'); }
			catch (HTTPException $e) { $this->assertSame(400,$e->getCode()); }
		}
		$this->assertIsInt($this->publishFailure(255));
		$this->assertNull($this->publishFailure(255));
		$this->assertSame(1,$this->head());
		$this->assertIsInt($this->publishFailure(17));
		$this->assertSame(2,$this->head());
		$this->assertSame(0,(int)Zotero_DB::valueQuery('SELECT COUNT(*) FROM attachmentEmbeddings WHERE sourceHash=?',$this->sourceHash));
		$page = $this->work($this->libraries[0]);
		$this->assertSame([], $page['items']);
		$this->assertSame(1, $page['scanned']);
		$this->assertTrue($page['canConfirm']);
		$this->assertNull($page['nextCursor']);
		$this->assertSame(['ABCD2345'], $this->discover(1));
		$this->register($this->candidate(),null);
		$this->assertSame(['ABCD2345'], $this->discover());
		$this->assertIsInt($this->adopt());
		$this->assertSame([], $this->discover());
		$this->assertNull($this->publishFailure(255));
		$this->assertSame(3,$this->head());
		$feed=Zotero_ItemEmbeddings::getChanges($this->libraries[0],['modelVersion'=>1,'sinceEmbeddingsVersion'=>2]);
		$this->assertArrayNotHasKey('status',$feed['items'][0]);
		$this->assertFalse($feed['items'][0]['hasChunks']);
	}

	// Node publishes extraction failures explicitly; PHP never derives them from SDT or caches them by model.
	public function testExtractionFailurePublicationAndLaterSuccess() {
		Zotero_DB::query('UPDATE sdtFiles SET size=NULL,failureCode=1 WHERE sourceHash=?',$this->sourceHash);
		$this->assertSame('missing',Zotero_AttachmentEmbeddings::lookup($this->context())['status']);
		$this->assertNull($this->adopt());
		$this->assertIsInt($this->publishFailure(1));
		Zotero_DB::query('UPDATE sdtFiles SET failureCode=2 WHERE sourceHash=?',$this->sourceHash);
		$feed=Zotero_ItemEmbeddings::getChanges($this->libraries[0],['modelVersion'=>1]);
		$this->assertSame(['kind'=>'attachment','itemKey'=>'ABCD2345','embeddingsVersion'=>1,
			'sourceHash'=>$this->sourceHash,'failureCode'=>1],$feed['items'][0]);
		$this->assertIsInt($this->publishFailure(2));
		$this->assertSame([], $this->discover());
		$this->register($this->candidate());
		$this->assertSame(['ABCD2345'], $this->discover());
		$this->assertIsInt($this->adopt());
		$this->assertSame(3,$this->head());
	}

	public function testHardDeletionCascadesOutcomesWithoutDeletingSharedArtifacts() {
		$this->register($this->candidate()); $this->adopt(); $this->adopt(1);
		$bucket = Z_CONFIG::$S3_BUCKET_FULLTEXT;
		Z_CONFIG::$S3_BUCKET_FULLTEXT = 'fulltext-test';
		$this->mock->append(new \Aws\Result()); // Existing full-text cleanup is independent of semantic artifacts.
		try {
			Zotero_DB::beginTransaction();
			Zotero_Libraries::updateVersionAndTimestamp($this->libraries[0]);
			Zotero_Items::delete($this->libraries[0],'ABCD2345');
			Zotero_DB::commit();
		}
		finally { Z_CONFIG::$S3_BUCKET_FULLTEXT = $bucket; }
		$this->assertSame(0,(int)Zotero_DB::valueQuery('SELECT COUNT(*) FROM itemAttachmentEmbeddings WHERE libraryID=?',$this->libraries[0],$this->shard));
		$this->assertSame(1,(int)Zotero_DB::valueQuery('SELECT COUNT(*) FROM itemAttachmentEmbeddings WHERE libraryID=?',$this->libraries[1],$this->shard));
		$this->assertSame(1,(int)Zotero_DB::valueQuery('SELECT COUNT(*) FROM attachmentEmbeddings WHERE sourceHash=?',$this->sourceHash));
	}

	public function testReadingAndMetadataPreserveAllModelsButSourceChangesInvalidate() {
		$this->register($this->candidate()); $this->adopt();
		Zotero_DB::query('INSERT INTO libraryEmbeddingModels (libraryID,modelVersion,clientLastDemand) VALUES (?,2,NOW())',$this->libraries[0], $this->shard);
		$second=$this->candidate(); $second->modelVersion=2; $this->register($second);
		Zotero_ItemEmbeddings::importItems($this->libraries[0],2,[(object)['itemKey'=>'ABCD2345','sourceHash'=>$this->sourceHash]]);
		$parentID=Zotero_ID::get('items');
		Zotero_DB::query("INSERT INTO items (itemID,libraryID,itemTypeID,`key`,version,dateAdded,dateModified,serverDateModified) VALUES (?,?,2,'WXYZ2345',1,NOW(),NOW(),NOW())",[$parentID,$this->libraries[0]],$this->shard);
		$item=Zotero_Items::get($this->libraries[0],$this->items[0]);
		Zotero_DB::beginTransaction(); Zotero_Libraries::updateVersionAndTimestamp($this->libraries[0]);
		$item->setField('title','Renamed PDF'); $item->attachmentLastRead=strtotime('2026-11-10T12:00:00Z');
		$item->attachmentFilename='renamed.pdf'; $item->attachmentStorageModTime=123456789; $item->save(); Zotero_DB::commit();
		$this->assertSame(2,(int)Zotero_DB::valueQuery('SELECT COUNT(*) FROM itemAttachmentEmbeddings WHERE itemID=?',$item->id,$this->shard));
		$this->assertSame([],$this->discover());
		foreach ([1,2] as $model) {
			$this->assertNull(Zotero_ItemEmbeddings::importItems($this->libraries[0],$model,[(object)['itemKey'=>'ABCD2345','sourceHash'=>$this->sourceHash]]));
		}
		// Moving a PDF to a different parent does not change its content.
		Zotero_DB::beginTransaction(); Zotero_Libraries::updateVersionAndTimestamp($this->libraries[0]);
		$item->setSource($parentID); $item->save(); Zotero_DB::commit();
		$this->assertSame(2,(int)Zotero_DB::valueQuery('SELECT COUNT(*) FROM itemAttachmentEmbeddings WHERE itemID=?',$item->id,$this->shard));
		foreach ([1,2] as $model) {
			$this->assertNull(Zotero_ItemEmbeddings::importItems($this->libraries[0],$model,[(object)['itemKey'=>'ABCD2345','sourceHash'=>$this->sourceHash]]));
		}
		Zotero_DB::beginTransaction(); Zotero_Libraries::updateVersionAndTimestamp($this->libraries[0]);
		$item->attachmentMIMEType='text/plain'; $item->save(); Zotero_DB::commit();
		$this->assertSame(0,(int)Zotero_DB::valueQuery('SELECT COUNT(*) FROM itemAttachmentEmbeddings WHERE itemID=?',$item->id,$this->shard));
		$this->assertSame(2,$this->head());
	}

	public function testPerItemDetachAndFileRebindingInvalidateOnlyAffectedOutcomes() {
		$this->register($this->candidate()); $this->adopt(); $this->adopt(1);
		Z_CONFIG::$SEMANTIC_INDEXING_QUEUE_URL = TEST_INDEXING_QUEUE_URL;
		foreach ($this->libraries as $library) Zotero_DB::query('UPDATE libraryEmbeddingModels SET indexSelected=1,indexCacheID=MD5(RAND()),indexLastDemand=NOW() WHERE libraryID=? AND modelVersion=1',$library, $this->shard);
		$this->mock->append(new \Aws\Result(['MessageId'=>'detach']));
		Zotero_Storage::deleteFileItemInfo(Zotero_Items::get($this->libraries[0],$this->items[0]));
		$this->assertSame(0,(int)Zotero_DB::valueQuery('SELECT COUNT(*) FROM itemAttachmentEmbeddings WHERE itemID=?',$this->items[0],$this->shard));
		$this->assertSame(1,(int)Zotero_DB::valueQuery('SELECT COUNT(*) FROM itemAttachmentEmbeddings WHERE itemID=?',$this->items[1],$this->shard));
		Zotero_SemanticSearch::flushRefreshes();
		$this->assertSame(['libraryID'=>$this->libraries[0],'refresh'=>['itemKeys'=>['ABCD2345']]],json_decode($this->mock->getLastCommand()['MessageBody'],true));
		$info=new Zotero_StorageFileInfo(); $info->hash=$this->sourceHash; $info->filename='rebound.pdf'; $info->mtime=0;
		$info->size=(int)Zotero_DB::valueQuery('SELECT size FROM storageFiles WHERE storageFileID=?',$this->fileID); $info->contentType='application/pdf';
		$fileID=Zotero_Storage::addFile($info); $item=Zotero_Items::get($this->libraries[1],$this->items[1]);
		try {
			$wakeups = Zotero_Storage::updateFileItemInfo($item,$fileID,$info);
			$this->assertSame([1=>2],$wakeups);
			$this->mock->append(new \Aws\Result(['MessageId'=>'rebind']));
			Zotero_SemanticSearch::flushRefreshes();
			$this->assertSame(['libraryID'=>$this->libraries[1],'refresh'=>['itemKeys'=>['ABCD2345']]],json_decode($this->mock->getLastCommand()['MessageBody'],true));
			$this->assertSame((int)$fileID,(int)Zotero_DB::valueQuery('SELECT storageFileID FROM storageFileItems WHERE itemID=?',$item->id,$this->shard));
			$this->assertEquals(1,Zotero_DB::valueQuery('SELECT COUNT(*) FROM itemAttachmentEmbeddings WHERE itemID=? AND embeddingsVersion IS NULL',$item->id,$this->shard));
			$this->assertIsInt($this->adopt(1)); // Same bytes reuse the master artifact after rebinding.
			$this->assertSame(2,$this->head(1));
		}
		finally {
			Zotero_Storage::deleteFileItemInfo($item);
			Zotero_DB::query('DELETE FROM storageFiles WHERE storageFileID=?',$fileID);
		}
	}

	// Trash affects search visibility, not generation, delivery or shared-file adoption.
	public function testTrashedAttachmentsAndParentsKeepTheirPublishedResults() {
		$libraryID=$this->libraries[0];
		$parentID=Zotero_ID::get('items');
		Zotero_DB::query("INSERT INTO items (itemID,libraryID,itemTypeID,`key`,version,dateAdded,dateModified,serverDateModified) VALUES (?,?,2,'WXYZ2345',1,NOW(),NOW(),NOW())",[$parentID,$libraryID],$this->shard);
		Zotero_DB::query('UPDATE itemAttachments SET sourceItemID=? WHERE itemID=?',[$parentID,$this->items[0]],$this->shard);
		$parent=Zotero_Items::get($libraryID,$parentID);
		$item=Zotero_Items::get($libraryID,$this->items[0]);
		try {
			Zotero_DB::beginTransaction(); Zotero_Libraries::updateVersionAndTimestamp($libraryID);
			$parent->deleted=true; $parent->save(); $item->deleted=true; $item->save(); Zotero_DB::commit();
			$this->assertSame(['ABCD2345'],$this->discover());
			$this->mock->append(new \Aws\Result([]));
			$this->assertCount(1,Zotero_SdtFiles::lookup($this->sdtRequest())['records']);
			$this->assertSame('missing',Zotero_AttachmentEmbeddings::lookup($this->context())['status']);
			$this->register($this->candidate());
			$this->assertIsInt($this->adopt());
			$hit=['kind'=>'chunk','libraryID'=>$libraryID,'modelVersion'=>1,'itemKey'=>'ABCD2345',
				'publicationVersion'=>$this->head(),'sourceHash'=>$this->sourceHash,'chunkID'=>'1','text'=>'PDF text','anchor'=>[]];
			// Restore each level independently; either remaining trash flag must still hide the hit.
			foreach ([null,$item,$parent] as $restored) {
				if ($restored) {
					Zotero_DB::beginTransaction(); Zotero_Libraries::updateVersionAndTimestamp($libraryID);
					$restored->deleted=false; $restored->save(); Zotero_DB::commit();
				}
				$this->assertSame(1,$this->head());
				$this->assertSame([],$this->discover());
				$this->assertNull($this->adopt());
				$this->assertSame($this->sourceHash,Zotero_ItemEmbeddings::getChanges($libraryID,['modelVersion'=>1])['items'][0]['sourceHash']);
			$this->assertCount(1,Zotero_ItemEmbeddings::publishedRows($libraryID,1,'chunks','',[]));
				$this->assertCount($restored === $parent ? 1 : 0,Zotero_SemanticSearch::validateHits($libraryID,1,[$hit]));
			}
		}
		finally { Zotero_Items::unload($parentID); }
	}

	public function testAttachmentOnlyDiscoveryPreservesSourcePagination() {
		$id = Zotero_ID::get('items');
		Zotero_DB::query("INSERT INTO items (itemID,libraryID,itemTypeID,`key`,version,dateAdded,dateModified,serverDateModified) VALUES (?,?,2,'WXYZ2345',1,NOW(),NOW(),NOW())",[$id,$this->libraries[0]],$this->shard);
		Zotero_DB::query("INSERT INTO itemData (itemID,fieldID,value,itemDataValueHash) VALUES (?,110,'Regular title',MD5('Regular title'))",$id,$this->shard);
		$body = (object)['sinceVersion'=>0,'maxItems'=>100,'scanLimit'=>1,'regularItems'=>true,'maxResponseBytes'=>4194304];
		$first = Zotero_ItemEmbeddings::getItemsToProcess($this->libraries[0],1,$body);
		$body->regularItems = false;
		$this->assertSame($first,Zotero_ItemEmbeddings::getItemsToProcess($this->libraries[0],1,$body));
		$this->assertSame(['ABCD2345'],array_column($first['items'],'itemKey'));
		$body->upperVersion = $first['upperVersion']; $body->after = $first['nextCursor'];
		$last = Zotero_ItemEmbeddings::getItemsToProcess($this->libraries[0],1,$body);
		$this->assertSame(1,$last['scanned']); $this->assertSame([],$last['items']); $this->assertNull($last['nextCursor']);
		$body->regularItems = true;
		$regular = Zotero_ItemEmbeddings::getItemsToProcess($this->libraries[0],1,$body);
		$this->assertSame(['WXYZ2345'],array_column($regular['items'],'itemKey'));
		$this->assertSame($last['upperVersion'],$regular['upperVersion']); $this->assertSame($last['scanned'],$regular['scanned']);

		$this->register($this->candidate()); $this->adopt();
		unset($body->upperVersion,$body->after);
		$completed = Zotero_ItemEmbeddings::getItemsToProcess($this->libraries[0],1,$body);
		$this->assertSame(1,$completed['scanned']);
		$this->assertSame([],$completed['items']);
		$this->assertSame([1,(string)$this->items[0]],$completed['nextCursor']);
		$body->upperVersion = $completed['upperVersion']; $body->after = $completed['nextCursor'];
		$this->assertSame(['WXYZ2345'],array_column(Zotero_ItemEmbeddings::getItemsToProcess($this->libraries[0],1,$body)['items'],'itemKey'));
	}

	// Discovery uses shard bindings; lookup discards a candidate whose master file has disappeared.
	public function testDiscoveryDefersMissingStorageFilesToLookup() {
		Zotero_DB::query('DELETE FROM storageFiles WHERE storageFileID=?',$this->fileID);
		$this->assertSame(['ABCD2345'],$this->discover());
		$this->assertSame(['status'=>'discarded'],Zotero_AttachmentEmbeddings::lookup($this->context()));
	}

	// PHP supplies source facts; workers own download limits and can reuse cached results.
	public function testSourceSizeIsWorkerOwnedAndCachedResultsRemainReusable() {
		$this->register($this->candidate());
		$ready=Zotero_AttachmentEmbeddings::lookup($this->context());
		Zotero_DB::query('UPDATE storageFiles SET size=? WHERE storageFileID=?',[150 * 1024 * 1024,$this->fileID]);
		Zotero_DB::query('UPDATE storageFileItems SET size=? WHERE storageFileID=?',[150 * 1024 * 1024,$this->fileID],$this->shard);
		$this->assertSame(['ABCD2345'],$this->discover());
		$this->mock->append(new \Aws\Result([]));
		$this->assertCount(1,Zotero_SdtFiles::lookup($this->sdtRequest())['records']);
		Zotero_DB::query('DELETE FROM sdtFiles WHERE sourceHash=?',$this->sourceHash);
		$this->mock->append(new \Aws\Result([])); // Original-file HEAD before signing the download URL.
		$this->assertSame([],Zotero_SdtFiles::lookup($this->sdtRequest())['records']);
		$this->assertSame($ready,Zotero_AttachmentEmbeddings::lookup($this->context())); // Reuse does not download the original.
		$this->assertSame(['ABCD2345'],array_column($this->work($this->libraries[0],1,false)['items'],'itemKey'));
	}

	// A MIME refusal is library-owned; another item with the same bytes can still generate and publish.
	public function testUnsupportedMetadataPublishesWithoutPoisoningSharedContent() {
		Zotero_DB::query("UPDATE itemAttachments SET mimeType='image/png' WHERE itemID=?",$this->items[0],$this->shard);
		$this->assertSame(['ABCD2345'],$this->discover());
		$source=Zotero_SdtFiles::getFileSource($this->libraries[0],'ABCD2345')[0];
		$refusal=(object)['itemKey'=>'ABCD2345','sourceHash'=>$this->sourceHash,'itemVersion'=>$source['itemVersion'],'failureCode'=>5];
		$import=fn() => Zotero_ItemEmbeddings::importItems($this->libraries[0],1,[$refusal]);
		$this->assertIsInt($import());
		$this->assertNull($import());
		$this->assertSame(1,$this->head());
		$this->assertFalse(Zotero_DB::valueQuery('SELECT 1 FROM attachmentEmbeddings WHERE sourceHash=?',$this->sourceHash));
		$this->assertSame('missing',Zotero_AttachmentEmbeddings::lookup($this->context(1))['status']);
		$this->assertSame(5,Zotero_ItemEmbeddings::getChanges($this->libraries[0],['modelVersion'=>1])['items'][0]['failureCode']);
		$this->register($this->candidate());
		$this->assertIsInt($this->adopt());
		$this->assertNull(Zotero_DB::valueQuery('SELECT failureCode FROM itemAttachmentEmbeddings WHERE itemID=?',$this->items[0],$this->shard));
		$this->assertSame(2,$this->head());
		// A stale metadata report cannot downgrade a success or survive a source/MIME edit.
		Zotero_DB::beginTransaction(); Zotero_Libraries::updateVersionAndTimestamp($this->libraries[0]);
		$item=Zotero_Items::get($this->libraries[0],$this->items[0]); $item->attachmentMIMEType='application/pdf'; $item->save(); Zotero_DB::commit();
		$this->assertNull($import());
		$this->assertIsInt($this->adopt());
	}

	private function work($libraryID, $modelVersion = 1, $regular = true) {
		return Zotero_ItemEmbeddings::getItemsToProcess($libraryID,$modelVersion,(object)['sinceVersion'=>0,'maxItems'=>100,'scanLimit'=>100,'regularItems'=>$regular,
			'maxResponseBytes'=>4194304]);
	}

}
