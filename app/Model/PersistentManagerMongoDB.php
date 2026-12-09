<?php

namespace Acd\Model;

use MongoDB\BSON\ObjectID;
use Acd\Model\Exception\PersistentManagerMongoDBException;
use Acd\Model\Mongodb\Filter;
use Acd\Lib\MongoDBRef;

class PersistentManagerMongoDB implements iPersistentManager
{
	private $db;
	// Hijos leídos por lotes durante el load() en curso; se vacía al terminar, así que nunca pasa de una carga a otra
	private array $referenceDocuments = [];
	private int $referenceBatchSize = 0;
	private const MAX_REFERENCE_DOCUMENTS = 1024;
	const STRUCTURE_TYPE_COLLECTION = '_collection';
	private $structuresCache;
	public function initialize($structureDo)
	{
		//TODO: Ver cóm pasarle el servidor, porque si es '' no funciona.
		$mongo = new \MongoDB\Client($_ENV['ACD_MONGODB_SERVER']);
		$this->db = $mongo->selectDatabase($_ENV['ACD_MONGODB_DB']);
	}
	public function isInitialized($structureDo)
	{
		return isset($this->db);
	}
	private function getFilters($query)
	{
		$filters = [];
		if ($query->getCondition('validity-date')) {
			$filters['validity-date'] = $query->getCondition('validity-date');
		}
		if ($query->getCondition('profile')) {
			$filters['profile'] = $query->getCondition('profile');
		}
		return $filters;
	}
	public function load($structureDo, $query)
	{
		// Sin definir o no numérico: 50. Con 0 se leen los hijos de uno en uno
		$size = $_ENV['ACD_REFERENCE_BATCH_SIZE'] ?? null;
		$this->referenceBatchSize = ctype_digit((string) $size) ? min(100, (int) $size) : 50;
		try {
			return $this->loadQuery($structureDo, $query);
		} finally {
			// Los guardados del editor y los scripts que duran mucho deben volver a leer de Mongo
			$this->referenceDocuments = [];
		}
	}
	private function loadQuery($structureDo, $query)
	{
		$filters = $this->getFilters($query);
		//if ($this->isInitialized($structureDo)) {
		switch ($query->getType()) {
			case 'id':
				return $this->loadById($structureDo, $query->getCondition());
				break;
			case 'id-deep':
				return $this->loadIdDepth($structureDo, $query->getCondition('id'), $query->getDepth(), $filters);
				break;
			case 'alias-id-deep':
				return $this->loadAliasIdDepth($structureDo, $query->getCondition('id'), $query->getDepth(), $filters);
				break;
			case 'tag-one-deep': // First element matching with tag
				$contentsTemp = $this->loadTagOneDepth($structureDo, $query->getCondition('tags'), $query->getDepth(), $filters);
				return is_null($contentsTemp) ? null : $contentsTemp->one();
				break;
			case 'tag-deep': // Elements matching with tag
				return $this->loadTagDepth($structureDo, $query->getCondition('tags'), $query, $filters);
				break;
			case 'field-value':
				return $this->loadFieldValue($structureDo, $query->getCondition('data_value_query'), $query);
				break;
			case 'all':
				return $this->loadAll($structureDo, $query);
				break;
			case 'editor-search':
				return $this->loadEditorSearch($structureDo, $query);
				break;
			case 'shortlink-search':
				return $this->loadShortlinkSearch($structureDo, $query);
				break;
			case 'countParents':
				return $this->countParents($structureDo, $query);
				break;
			case 'parents':
				return $this->parents($structureDo, $query);
				break;
			case 'count-alias-id':
				return $this->countAliasId($structureDo, $query);
				break;
			case 'difuse-alias-id':
				return $this->difuseAliasId($structureDo, $query->getCondition('id'), $filters);
				break;
			case 'meta-information':
				return $this->metaInformation($structureDo, $query->getCondition('id'));
				break;
			default:
				throw new PersistentStorageQueryTypeNotImplemented('Query type [' . $query->getType() . '] not implemented');
				break;
		}
		//}
		//else {
		//	// Structure empty
		//	return new Collection();
		//}
	}
	public function save($structureDo, $contentDo)
	{
		if (!$this->isInitialized($structureDo)) {
			$this->initialize($structureDo);
		}
		// TODO	 revisar
		$aIdChildsRelated = []; // Store all related content id
		$mongoCollection = $this->db->content;
		$insert = $contentDo->tokenizeData();
		$insert['id_structure'] = $structureDo->getId();
		// Replace relations by MongoDBRefs
		$bChildsRelated = false;
		$oIdChildsRelated = [];
		foreach ($structureDo->getFields() as $field) {
			$key = $field->getId();
			$value = $insert['data'][$key];
			switch ($field->getType()) {
				case $field::TYPE_CONTENT:
					// Relation
					if ($value['ref']) {
						$mongoId = new ObjectID($value['ref']);
						//						$insert['data'][$key]['ref'] = \MongoDBRef::create('content', new \MongoId($value['ref']));
						$insert['data'][$key]['ref'] = MongoDBRef::create('content', $mongoId);
						$insert['data'][$key]['id_structure'] = $value['id_structure'];

						$oIdChildsRelated[] = $insert['data'][$key]['ref']; // For table relations
					}
					$bChildsRelated = true;
					break;
				case $field::TYPE_COLLECTION:
					// Collection relation
					if (!is_array($value)) {
						$value = [];
					}
					foreach ($value as $id => $item) {
						$mongoId = new ObjectID($item['ref']);
						//						$value[$id]['ref'] = \MongoDBRef::create('content', new \MongoId($item['ref']));
						$value[$id]['ref'] = MongoDBRef::create('content', $mongoId);
						$value[$id]['id_structure'] = $item['id_structure'];


						$oIdChildsRelated[] = $value[$id]['ref']; // For table relations
					}
					$insert['data'][$key] = [
						'id_structure' => self::STRUCTURE_TYPE_COLLECTION,
						'ref' => $value
					];
					$bChildsRelated = true;
					break;
				default:
					// Other type no treatment is necessary
					break;
			}
		}
		unset($insert['id']);
		$insert['save_ts'] = time(); // Log, timestamp for last save / update operation
		if ($contentDo->getId()) {
			$oId = new ObjectID($contentDo->getId());

			$mongoCollection->updateOne(['_id' => $oId], ['$set' => $insert]);
		} else {
			$result = $mongoCollection->insertOne($insert);
			$contentDo->setId($result->getInsertedId());
			$oId = new ObjectID($result->getInsertedId());
		}
		if ($bChildsRelated) {
			$this->updateRelations($this->db, MongoDBRef::create('content', $oId), $oIdChildsRelated);
		}

		return $contentDo;
	}

	private function updateRelations($db, $parent, $children)
	{
		// Redundant cache content relations
		$mongoCollection = $db->relation;
		// emptying old relations & add news
		$mongoCollection->deleteMany(['parent' => $parent]);
		foreach ($children as $child) {
			$mongoCollection->insertOne([
				'parent' => $parent,
				'child' => $child
			]);
		}
	}

	public function delete($structureDo, $idContent)
	{
		if (!$this->isInitialized($structureDo)) {
			$this->initialize($structureDo);
		}
		// TODO revisar
		// It is not allowed to delete a content with relations, beacause break integrity
		$query = new Query();
		$query->setType('countParents');
		$query->setCondition($idContent);
		$numRelations = $this->countParents($structureDo, $query);
		if ($numRelations > 0) {
			throw new PersistentManagerMongoDBException("Delete failed, the content has $numRelations relationships", self::DELETE_FAILED);
		} else {
			$mongoCollection = $this->db->selectCollection('content');
			$oId = new ObjectID($idContent);
			$mongoCollection->deleteOne(['_id' => $oId]);
		}

		$this->updateRelations($this->db, MongoDBRef::create('content', $oId), array());
	}

	private function loadById($structureDo, $id)
	{
		if (!$this->isInitialized($structureDo)) {
			$this->initialize($structureDo);
		}
		//$id = $query->getCondition();
		// TODO revisar
		$mongoCollection = $this->db->content;
		try {
			$oId = new ObjectID($id);
		} catch (\Exception $e) {
			return NULL;
		}
		try {
			$key = (string) $oId;
			if (array_key_exists($key, $this->referenceDocuments)) {
				// Ya leído y normalizado por prefetchReferences(); null si no existe
				$documentFound = $this->referenceDocuments[$key];
			} else {
				$documentFound = $mongoCollection->findOne(["_id" => $oId], [
					'typeMap' => [
						'array' => 'array',
						'root' => 'array',
						'document' => 'array'
					]
				]);
				if ($documentFound) {
					$documentFound = $this->normalizeDocument($documentFound);
				}
			}
			if ($documentFound) {
				// Aunque el documento se reutilice, los arrays de PHP se copian al modificarse
				// y cada aparición crea sus propios objetos
				$contentFound = new ContentDo();
				$contentFound->load($documentFound, $structureDo);
			} else {
				$contentFound = null;
			}
		} catch (\Exception $e) {
			$contentFound = null;
		}

		return $contentFound;
	}

	/**
	 * Lee en lotes los hijos de los campos content y collection de un contenido,
	 * para que loadById() los encuentre en $referenceDocuments en vez de pedirlos uno a uno.
	 */
	private function prefetchReferences($fields): void
	{
		$ids = [];
		foreach ($fields as $field) {
			$value = $field->getValue();
			$references = match ($field->getType()) {
				'content' => [$value],
				'collection' => is_array($value) ? $value : [],
				default => [],
			};
			foreach ($references as $reference) {
				if (!is_array($reference) || empty($reference['id_structure']) || !is_string($reference['ref'] ?? null)) continue;
				$id = strtolower($reference['ref']);
				if (strlen($id) === 24 && ctype_xdigit($id) && !array_key_exists($id, $this->referenceDocuments)) {
					$ids[$id] = new ObjectID($id);
				}
			}
		}
		// Memoria acotada: por encima del límite, el resto de hijos se leen uno a uno
		$ids = array_slice($ids, 0, max(0, self::MAX_REFERENCE_DOCUMENTS - count($this->referenceDocuments)), true);

		foreach (array_chunk($ids, $this->referenceBatchSize, true) as $batch) {
			try {
				// Los ids que Mongo no devuelve no existen
				$documents = array_fill_keys(array_keys($batch), null);
				$cursor = $this->db->content->find(['_id' => ['$in' => array_values($batch)]], [
					'typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']
				]);
				foreach ($cursor as $document) {
					$documents[(string) $document['_id']] = $document;
				}
			} catch (\Exception $e) {
				// Si falla la lectura de un lote, sus hijos y los de los lotes siguientes se leen uno a uno
				return;
			}
			foreach ($documents as $id => $document) {
				try {
					$this->referenceDocuments[$id] = $document === null ? null : $this->normalizeDocument($document);
				} catch (\Exception $e) {
					// No se guarda: loadById() lo leerá y tratará el error como siempre
				}
			}
		}
	}

	/**
	 * Lee en lotes las estructuras de las referencias que aún no están en $structuresCache,
	 * para que getStructure() las encuentre ahí en vez de pedirlas una a una.
	 */
	private function prefetchStructures(array $fields): void
	{
		$storage = $_ENV['ACD_DEFAULT_STORAGE'] ?? null;
		if ($storage === null || $storage !== ($_ENV['ACD_STORAGE_TYPE_MONGODB'] ?? null)) return;
		$ids = [];
		foreach ($fields as $field) {
			$value = $field->getValue();
			// Las mismas referencias para las que el recorrido llama a getStructure()
			$references = match ($field->getType()) {
				'content' => !empty($value['id_structure']) ? [$value] : [],
				'collection' => is_array($value) ? $value : [],
				default => [],
			};
			foreach ($references as $reference) {
				$id = $reference['id_structure'] ?? null;
				if ((is_string($id) || is_int($id)) && !isset($this->structuresCache[$id])) {
					$ids[$id] = $id;
				}
			}
		}

		foreach (array_chunk($ids, $this->referenceBatchSize) as $batch) {
			try {
				$documents = (new PersistentStructureManagerMongoDB())->loadByIds($batch);
			} catch (\Exception $e) {
				// Si falla la lectura de un lote, getStructure() lee sus estructuras y las de los siguientes una a una
				return;
			}
			foreach ($documents as $id => $document) {
				$structure = new StructureDo();
				$structure->setId($id);
				try {
					$structure->load($document);
					$this->structuresCache[$id] = $structure;
				} catch (\Exception $e) {
					// No se guarda: getStructure() la leerá y tratará el error como siempre
				}
			}
		}
	}

	// Transform a mongodb document to normalized document (aseptic persistent storage)
	//TODO ver por qué no puede meterse dentro de normalizeDocument
	function normalizeRef($DBRef)
	{
		return [
			'ref' => (string) $DBRef['ref']['$id'],
			'id_structure' => $DBRef['id_structure']
			// value
			// TODO instance
		];
	}
	/*
	Sample of docs
	Simple relation
	----------------------
	{
			"_id" : ObjectId("54f5c87f6803fa670c8b4567"),
			"data" : {
					"titulo" : "Foto 1",
					"imagen" : {
							"ref" : DBRef("content", ObjectId("54f5c8016803fa7c058b4568")),
							"id_structure" : "imagen",
					},
					"enlace" : {
							"ref" : DBRef("content", ObjectId("54f5c82b6803fabb068b4567")),
							"id_structure" : "enlace",
					}
			},
			"id_structure" : "item_mosaico",
			"title" : "El segundo del mosaico"
	}

	Collection relation
	---------------------------
	{
			"_id" : ObjectId("54f5abce6803fa59088b4567"),
			"data" : {
					"elementos" : {
							"id_structure" : "_collection",
							"ref" : [
									{
											"ref" : DBRef("content", ObjectId("54f5a6f66803fa7c058b4567")),
											"id_structure" : "item_mosaico"
									},
									{
											"ref" : DBRef("content", ObjectId("54f5c87f6803fa670c8b4567")),
											"id_structure" : "item_mosaico"
									}
							]
					},
					"titulo" : "¡Un mosaico!"
			},
			"id_structure" : "mosaico",
			"title" : "Primer mosaico"
	}

	*/
	private function normalizeDocument($document)
	{
		$document['id'] = (string) $document['_id'];

		foreach ($document['data'] as $key => $value) {
			// External content
			if (isset($value['ref']) && MongoDBRef::isRef($value['ref'])) {
				$document['data'][$key] = $this->normalizeRef($value);
			}
			// Collection
			elseif (is_array($value) && isset($value['id_structure']) && $value['id_structure'] === self::STRUCTURE_TYPE_COLLECTION) {
				// Atention: $value for simple relation it is also an array
				$normalizedRef = array();
				foreach ($value['ref'] as $collectionValue) {
					$normalizedRef[] = $this->normalizeRef($collectionValue);
				}
				$document['data'][$key] = $normalizedRef;
				// TODO instance
			}
		}
		unset($document['_id']);

		return $document;
	}
	// Cache from structure data
	// TODO Unify in iPersistentStructure Manager?
	private function getStructure($id)
	{
		if (!isset($this->structuresCache[$id])) {
			$structure = new structureDo();
			$structure->setId($id);
			$structure->loadFromFile();
			$this->structuresCache[$id] = $structure;
		}

		return $this->structuresCache[$id];
	}
	private function loadTagOneDepth($structureDo, $tags, $depth, $filters = [])
	{
		if (!$this->isInitialized($structureDo)) {
			$this->initialize($structureDo);
		}
		$mongoCollection = $this->db->content;
		// db.content.find({"tags":{ $in : ["portadacine"]}, "id_structure" : "padre"}).pretty()
		$documentFound = $mongoCollection->findOne(['tags' => ['$in' => $tags], 'id_structure' => $structureDo->getId()]);
		if ($documentFound) {
			return $this->loadIdDepth($structureDo, (string) $documentFound['_id'], $depth, $filters);
		} else {
			return null;
		}
	}
	private function loadTagDepth($structureDo, $tags, $query, $filters = [])
	{
		if (!$this->isInitialized($structureDo)) {
			$this->initialize($structureDo);
		}
		$depth = $query->getDepth();
		// Set pagination limits
		$limits = $query->getLimits();
		$mongoCollection = $this->db->content;
		// db.content.find({"tags":{ $in : ["portadacine"]}, "id_structure" : "padre"}).pretty()
		$queryObject = $query;

		$query = [];

		if (!empty($tags)) {
			$query['tags'] = ['$in' => $tags];
		}

		$query['id_structure'] = $structureDo->getId();

		$validityDate = $queryObject->getCondition('validity-date');
		$validityFrom = $queryObject->getCondition('validity-from');
		$validityTo = $queryObject->getCondition('validity-to');

		if ($validityDate) {
			$query = Filter::add($query, Filter::periodOfValidity('period_of_validity', $validityDate));
		} elseif ($validityFrom || $validityTo) {
			$query = Filter::add($query, Filter::periodOfValidityRange('period_of_validity', $validityFrom, $validityTo));
		}

		$opciones = [];

		if ($limits) {
			$opciones['skip'] = $limits->getLower();
			$opciones['limit'] = $limits->getUpper() - $limits->getLower();
		}

		$opciones['typeMap'] = [
			'array' => 'array',
			'root' => 'array',
			'document' => 'array'
		];

		if (!is_null($queryObject->getOrder())) {
			$orderTranslation = [
				'asc' => ['save_ts' => 1],
				'desc' => ['save_ts' => -1]
			];

			$order = $queryObject->getOrder();
			if (isset($orderTranslation[$order])) {
				$opciones['sort'] = $orderTranslation[$order];
			} else {
				$opciones['sort'] = ['data.titulo' => -1];
			}
		} else {
			$opciones['sort'] = ['data.titulo' => -1];
		}

		$cursor = $mongoCollection->find($query, $opciones);

		$result = new ContentsDo();
		foreach ($cursor as $documentFound) {
			$test = $this->loadIdDepth($structureDo, (string) $documentFound['_id'], $depth, $filters);

			if (!is_null($test)) {
				$result->add($test->one());
			}
		}

		$limits->setTotal($mongoCollection->countDocuments($query));
		$result->setLimits($limits);
		return $result;
	}
	private function loadAliasIdDepth($structureDo, $idContent, $depth, $filters = [])
	{
		if (!$this->isInitialized($structureDo)) {
			$this->initialize($structureDo);
		}
		$mongoCollection = $this->db->selectCollection('content');
		$filter = [];
		$filter['alias_id'] = $idContent;
		$filter['id_structure'] = $structureDo->getId();
		$validityDate = $filters['validity-date'] ?? null;
		$filter = Filter::add($filter, Filter::periodOfValidity('period_of_validity', $validityDate));
		$profile = $filters['profile'] ?? null;
		$filter = Filter::add($filter, Filter::profile($profile));
		$documentFound = $mongoCollection->findOne($filter, ['projection' => ["_id" => 1]]);
		if ($documentFound) {
			return $this->loadIdDepth($structureDo, (string) $documentFound['_id'], $depth, $filters);
		} else {
			return null;
		}
	}
	private function loadIdDepth($structureDo, $idContent, $depth, $filters = [])
	{
		if (!($depth > 0)) return null;
		$validityDate = $filters['validity-date'] ?? null;
		$profile = $filters['profile'] ?? '';
		$content = $this->loadById($structureDo, $idContent);
		if (!$content || !$content->checkValidityDate($validityDate) || !$content->checkProfile($profile)) return null;

		// Se recorre el árbol por niveles para leer de una vez los hijos de todos los contenidos de un nivel.
		// Cada elemento es un contenido ya cargado y la profundidad que queda para sus hijos.
		$level = [[$content, $depth - 1]];
		while ($level) {
			if ($this->referenceBatchSize > 0) {
				// Campos de relación con valor: todos para las estructuras, que se piden también sin profundidad
				// como en loadChild(), y solo los de contenidos con profundidad para los hijos
				$fields = [];
				$fieldsToExpand = [];
				foreach ($level as [$node, $childDepth]) {
					foreach ($node->getFields() as $field) {
						if (!in_array($field->getType(), ['content', 'collection'], true) || !$field->getValue()) continue;
						$fields[] = $field;
						if ($childDepth > 0) $fieldsToExpand[] = $field;
					}
				}
				if ($fields) $this->prefetchStructures($fields);
				if ($fieldsToExpand) $this->prefetchReferences($fieldsToExpand);
			}
			$nextLevel = [];
			foreach ($level as [$node, $childDepth]) {
				foreach ($node->getFields() as $field) {
					switch ($field->getType()) {
						case 'content':
							$value = $field->getValue();
							$child = $value && $value['id_structure'] ? $this->loadChild($value, $childDepth, $filters, $nextLevel) : null;
							// Sin vigencia, sin perfil o sin profundidad el campo queda vacío
							$field->setValue($child);
							break;
						case 'collection':
							$children = new ContentsDo();
							foreach ($field->getValue() ?: [] as $item) {
								$child = $this->loadChild($item, $childDepth, $filters, $nextLevel);
								if ($child) $children->add($child);
							}
							$field->setValue($children);
							break;
					}
				}
			}
			$level = $nextLevel;
		}
		$result = new ContentsDo();
		$result->add($content, $idContent);
		return $result;
	}

	/**
	 * Carga el contenido de una referencia y, si es válido y quedan niveles, lo añade a $nextLevel para cargar sus hijos.
	 * Devuelve null si no hay profundidad, si no existe o si no cumple la vigencia o el perfil.
	 */
	private function loadChild($reference, $depth, $filters, array &$nextLevel)
	{
		// La estructura se pide también sin profundidad, como hacía el recorrido recursivo
		$structureDo = $this->getStructure($reference['id_structure']);
		if (!($depth > 0)) return null;
		$child = $this->loadById($structureDo, $reference['ref']);
		if (!$child || !$child->checkValidityDate($filters['validity-date'] ?? null) || !$child->checkProfile($filters['profile'] ?? '')) return null;
		$nextLevel[] = [$child, $depth - 1];
		return $child;
	}

	private function loadAll($structureDo, $query)
	{
		if (!$this->isInitialized($structureDo)) {
			$this->initialize($structureDo);
		}
		$mongoCollection = $this->db->content;
		$byStructureQuery = array('id_structure' => $structureDo->getId());
		// Set pagination limits
		$limits = $query->getLimits();

		//TODO [GW-21] Importante, controlar de otra manera la gestión del filtrado de estos elementos
		if (Auth::getRol() === $_ENV['ACD_ROL_EDITOR']) {
			$byStructureQuery['tags'] = ['$nin' => ['blog']];
		}

		$cursor = $mongoCollection->find($byStructureQuery, [
			'sort' => ['_id' => -1],
			'skip' => $limits->getLower(),
			'limit' => $limits->getUpper() - $limits->getLower(),
			'typeMap' => [
				'array' => 'array',
				'root' => 'array',
				'document' => 'array'
			]
		]);
		//		$cursor->sort(array( '_id' => -1))
		//			->skip($limits->getLower())->limit($limits->getUpper()-$limits->getLower()); // Limits
		//		$limits->setTotal($cursor->count());
		$result = new ContentsDo();
		foreach ($cursor as $documentFound) {
			$documentFound = $this->normalizeDocument($documentFound);
			$contentFound = new ContentDo();
			$contentFound->load($documentFound, $structureDo);
			$result->add($contentFound, $documentFound['id']);
		}
		$limits->setTotal($mongoCollection->countDocuments($byStructureQuery));
		$result->setLimits($limits);

		return $result;
	}

	private function loadEditorSearch($structureDo, $query)
	{
		//db.content.find({"id_structure": "item_mosaico", "title" : /.*quinto.*/i}).pretty()
		//db.getCollection('content').find({$or : [{"alias_id" : "dos"}, {"title" : "dos"}, {"tags" : [{$in : 'dos'}]}], 'id_structure' : 'unimongo'})
		$filter = array();
		$stringFilter = [];

		$commonSearch = $query->getCondition()['all'] ?? '';
		$titleSearch = $query->getCondition()['title'] ?? '';
		$aliasIdSearch = $query->getCondition()['alias_id'] ?? '';
		$tagsSearch = $query->getCondition()['tags'] ?? '';

		if ($titleSearch != '' || $commonSearch != '') {
			$search = $titleSearch ?: $commonSearch;
			$escapedSearch = preg_quote($search, '/');

			$stringFilter[] = array('title' => array('$regex' => new \MongoDB\BSON\Regex("^.*$escapedSearch.*", 'i')));
		}

		if ($aliasIdSearch != '' || $commonSearch != '') {
			$search = $aliasIdSearch ?: $commonSearch;
			$escapedSearch = preg_quote($search, '/');

			$stringFilter[] = array('alias_id' => array('$regex' => new \MongoDB\BSON\Regex("^.*$escapedSearch.*", 'i')));
		}

		if ($tagsSearch != '' || $commonSearch != '') {
			$search = $tagsSearch ?: $commonSearch;

			$stringFilter[] = array('tags' => array('$in' => array($search)));
		}

		if (!empty($stringFilter)) {
			$filter['$or'] = $stringFilter;
		}
		if (isset($query->getCondition()['idStructure'])) {
			$filter['id_structure'] = $query->getCondition()['idStructure'];
		}

		if (!$this->isInitialized($structureDo)) {
			$this->initialize($structureDo);
		}
		// Set pagination limits
		$limits = $query->getLimits();
		$mongoCollection = $this->db->content;
		$cursor = $mongoCollection->find($filter, [
			'sort' => ['_id' => -1],
			'skip' => $limits->getLower(),
			'limit' => $limits->getUpper() - $limits->getLower(),
			'typeMap' => [
				'array' => 'array',
				'root' => 'array',
				'document' => 'array'
			]
		]);
		//		$cursor->sort(array( '_id' => -1))
		//			->skip($limits->getLower())->limit($limits->getUpper()-$limits->getLower()); // Limits
		//		$limits->setTotal($cursor->count());
		$result = new ContentsDo();

		foreach ($cursor as $documentFound) {
			$documentFound = $this->normalizeDocument($documentFound);
			$contentFound = new ContentDo();
			$contentFound->load($documentFound, $structureDo);
			$result->add($contentFound, $documentFound['id']);
		}

		$limits->setTotal($mongoCollection->countDocuments($filter));
		$result->setLimits($limits);
		return $result;
	}

	private function loadShortlinkSearch($structureDo, $query)
	{
		if (!$this->isInitialized($structureDo)) {
			$this->initialize($structureDo);
		}

		$conditions = $query->getCondition();
		$limits = $query->getLimits();

		if (!empty($conditions['alias_id'])) {
			return $this->loadAliasIdDepth($structureDo, $conditions['alias_id'], 1, !empty($conditions['validity-date']) ? ['validity-date' => $conditions['validity-date']] : []);
		}

		$filters = ['id_structure' => $structureDo->getId()];

		if (!empty($conditions['q'])) {
			// q is plain text, not a regular expression
			$escapedSearch = preg_quote($conditions['q'], '/');
			$filters['$or'] = [];
			$filters['$or'][] = ['title' => ['$regex' => new \MongoDB\BSON\Regex($escapedSearch, 'i')]];
			$filters['$or'][] = ['alias_id' => ['$regex' => new \MongoDB\BSON\Regex($escapedSearch, 'i')]];
			$filters['$or'][] = ['data.destino.href' => ['$regex' => new \MongoDB\BSON\Regex($escapedSearch, 'i')]];
		}

		if (!empty($conditions['validity-date'])) {
			$filters = Filter::add($filters, Filter::periodOfValidity('period_of_validity', $conditions['validity-date']));
		} else {
			if (!empty($conditions['validity-from']) || !empty($conditions['validity-to'])) {
				$filters = Filter::add($filters, Filter::periodOfValidityRange('period_of_validity', $conditions['validity-from'] ?? null, $conditions['validity-to'] ?? null));
			}
		}

		// Set pagination limits
		$mongoCollection = $this->db->content;
		$cursor = $mongoCollection->find($filters, [
			'sort' => ['_id' => -1],
			'skip' => $limits->getLower(),
			'limit' => $limits->getUpper() - $limits->getLower(),
			'typeMap' => [
				'array' => 'array',
				'root' => 'array',
				'document' => 'array'
			]
		]);

		$result = new ContentsDo();

		foreach ($cursor as $documentFound) {
			$documentFound = $this->normalizeDocument($documentFound);
			$contentFound = new ContentDo();
			$contentFound->load($documentFound, $structureDo);
			$result->add($contentFound, $documentFound['id']);
		}

		$limits->setTotal($mongoCollection->countDocuments($filters));
		$result->setLimits($limits);

		if ($result->length() > 0) {
			return $result;
		}

		return null;
	}

	private function countParents($structureDo, $query)
	{
		$id = $query->getCondition();
		if ($id == '') {
			return 0;
		}
		$mongold = new ObjectID($id);
		$filter = ['child' => MongoDBRef::create('content', $mongold)];

		if (!$this->isInitialized($structureDo)) {
			$this->initialize($structureDo);
		}
		$mongoCollection = $this->db->relation;
		$cursor = $mongoCollection->find($filter);

		return count($cursor->toArray());
		//		return $cursor->count();
		// db.relation.find({"child" : DBRef("content", ObjectId("5510618a06b13a931ca41c07"))}).pretty()
	}
	private function parents($structureDo, $query)
	{
		if (!$this->isInitialized($structureDo)) {
			$this->initialize($structureDo);
		}
		// Id's from parents
		$id = $query->getCondition();
		$mongold = new ObjectID($id);
		$filter = ['child' => MongoDBRef::create('content', $mongold)];
		$mongoCollection = $this->db->relation;
		$cursor = $mongoCollection->find($filter, ['typeMap' => [
			'array' => 'array',
			'root' => 'array',
			'document' => 'array'
		]]);
		$idParents = [];
		foreach ($cursor as $documentFound) {
			$idParents[] = $documentFound['parent']['$id'];
		}

		// Content of parents
		$filter = array('_id' => array('$in' => $idParents));
		$mongoCollection = $this->db->content;
		$cursor = $mongoCollection->find($filter, ['typeMap' => [
			'array' => 'array',
			'root' => 'array',
			'document' => 'array'
		]]);
		$result = new ContentsDo();
		foreach ($cursor as $documentFound) {
			$documentFound = $this->normalizeDocument($documentFound);
			$contentFound = new ContentDo();
			$structureDo->setId($documentFound['id_structure']);
			$contentFound->load($documentFound, $structureDo);
			$result->add($contentFound, $documentFound['id']);
		}

		return $result;
	}
	private function countAliasId($structureDo, $query)
	{
		// Exclude alias_id === ''
		if ($query->getCondition('alias_id')) {
			if (!$this->isInitialized($structureDo)) {
				$this->initialize($structureDo);
			}
			$mongoCollection = $this->db->content;
			$cursor = $mongoCollection->find($query->getCondition());

			return count($cursor->toArray());
		} else {
			return 0;
		}
	}
	private function difuseAliasId($structureDo, $id, $filters = [])
	{
		$aDirectoryParts = explode('/', $id);
		$aDirectory = [];
		$directoryTmp = '';
		$separator = ''; // First time is '' next is '/'
		foreach ($aDirectoryParts as $directory) {
			// Trim empty directory names
			if ($directory !== '') {
				$directoryTmp .= $separator . $directory;
				$separator = '/';
				$aDirectory[] = $directoryTmp;
			}
		}

    if (strlen(implode($aDirectory)) == 0) {
      $aDirectory = [];
      $aDirectory[] = $id;
    }

		$filter = [
			'alias_id' => [
				'$in' => $aDirectory
			]
		];
		// Add structureId filter
		if ($structureDo->getId()) {
			$filter['id_structure'] = $structureDo->getId();
		}
		$fields['projection'] = [
			'_id' => true,
			'id_structure' => true,
			'alias_id' => true,
			'period_of_validity' => true
		];

		if (!$this->isInitialized($structureDo)) {
			$this->initialize($structureDo);
		}
		$fields['sort'] = ['alias_id' => -1];

		$mongoCollection = $this->db->content;
		$cursor = $mongoCollection->find($filter, $fields);
		//$cursor->sort(array( 'alias_id' => -1));

		$result = [];
		$contentCheckValidity = new ContentDo(); // Object from date validity tester
		$validityDate = $filters['validity-date'] ?? null;
		foreach ($cursor as $documentFound) {
			$periodOfValidity = isset($documentFound['period_of_validity']) ? $documentFound['period_of_validity'] : null; // @$documentFound for retrocompatibility
			$contentCheckValidity->setPeriodOfValidity($periodOfValidity);
			if ($contentCheckValidity->checkValidityDate($validityDate)) {
				$result[] = [
					'id' => (string) $documentFound['_id'],
					'id_structure' => $documentFound['id_structure'],
					'alias_id' => $documentFound['alias_id']
				];
			}
		}

		return $result;
	}
	private function metaInformation($structureDo, $id, $filters = [])
	{
		if (!$this->isInitialized($structureDo)) {
			$this->initialize($structureDo);
		}
		$mongoCollection = $this->db->selectCollection('content');
		try {
			$oId = new ObjectID($id);
			//			$oId = new \MongoId($id);
		} catch (\Exception $e) {
			return null;
		}
		try {
			$documentFound = $mongoCollection->findOne(array("_id" => $oId));
			$documentFound = $this->normalizeDocument($documentFound);
			$structureDo = $this->getStructure($documentFound['id_structure']); // Recreate structure information
			$contentFound = new ContentDo();
			$contentFound->load($documentFound, $structureDo);
			$result = $contentFound;
		} catch (\Exception $e) {
			$result = null;
		}
		return $result;
	}
	private function loadFieldValue($structureDo, $dataValueQuery, $query)
	{
		// Transform load by field value in load by id
		if (!$this->isInitialized($structureDo)) {
			$this->initialize($structureDo);
		}
		$mongoCollection = $this->db->selectCollection('content');

		$limits = $query->getLimits();
		$deep = $query->getDepth();
		$filters = $this->getFilters($query);
		$result = new ContentsDo();
		// Build filter (TODO, find use of array_walk or similar)
		$filtersFields = ['id_structure' => $structureDo->getId()];
		foreach ($dataValueQuery as $queryKey => $queryValue) {
			$filtersFields['data.' . $queryKey] = $queryValue; // Search only in data fields
		}
		$cursor = $mongoCollection->find($filtersFields, [
			'skip' => $limits->getLower(),
			'limit' => $limits->getUpper() - $limits->getLower(),
			'typeMap' => [
				'array' => 'array',
				'root' => 'array',
				'document' => 'array'
			]
		]);
		//		$cursor->skip($limits->getLower())->limit($limits->getUpper()-$limits->getLower());
		foreach ($cursor as $documentFound) {
			$documentFound = $this->normalizeDocument($documentFound);
			$idContent = $documentFound['id'];
			$content = $this->loadIdDepth($structureDo, $idContent, $deep, $filters);
			if ($content) {
				$result->add($content->one(), $idContent);
			}
		}

		return $result;
	}
	public function getIndexes() {
		if (!$this->isInitialized(null)) {
			$this->initialize(null);
		}
		$indexes = [];
		$mongoCollection = $this->db->content;
		foreach ($mongoCollection->listIndexes() as $index) {
			$indexes[] = $index;
		}
		$mongoCollection = $this->db->relation;
		foreach ($mongoCollection->listIndexes() as $index) {
			$indexes[] = $index;
		}
		return $indexes;
	}
	public function createIndexes() {
		if (!$this->isInitialized(null)) {
			$this->initialize(null);
		}
		$mongoCollection = $this->db->content;
		$indexNamesContent = $mongoCollection->createIndexes([
			[ 'key' => [ 'alias_id' => 1] ] ,
			[ 'key' => [ 'id_structure' => 1, 'alias_id' => 1] ] ,
			[ 'key' => [ 'id_structure' => 1, 'tags' => 1] ] ,
		]);
		$mongoCollection = $this->db->relation;
		$indexNamesRelation = $mongoCollection->createIndexes([
			[ 'key' => [ 'child' => 1] ] ,
			[ 'key' => [ 'parent' => 1] ] ,
		]);
		return array_merge ($indexNamesContent, $indexNamesRelation);
	}
	public function dropIndexes() {
		if (!$this->isInitialized(null)) {
			$this->initialize(null);
		}
		$mongoCollection = $this->db->content;
		$resContent = $mongoCollection->dropIndexes();
		$mongoCollection = $this->db->relation;
		$resRelation = $mongoCollection->dropIndexes();

		return true;
	}
}
