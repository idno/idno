<?php

namespace Tests\Data {

    /**
     * Test the currently configured DataConcierge.
     */
    class DataConciergeTest extends \Tests\IdnoTestCase
    {

        public static $object;
        public static $uuid;
        public static $id;
        public static $url;

        public static $fts_objects;

        /**
         * Saves the generic data item the search and retrieval tests look for, and keeps its id, UUID and URL; only in the base test class, not in subclasses.
         */
        public static function setUpBeforeClass():void
        {
            if (get_called_class() === 'Tests\Data\DataConciergeTest') {
                $obj = new \Idno\Entities\GenericDataItem();
                $obj->setDatatype('UnitTestObject');
                $obj->setTitle("Unit Test Search Object");
                $obj->variable1 = 'test';
                $obj->variable2 = 'test again';
                $obj->rangeVariable = 'b';

                //echo "\n\n\nabout to save";
                $id = $obj->save(true); //die($id);

                // Save for later retrieval
                self::$id = $id;
                self::$uuid = $obj->getUUID();
                self::$url = $obj->getUrl();
                self::$object = $obj;
            }
        }

        /**
         * Versions test (if applicable)
         */
        public function testVersions()
        {
            if (is_callable([\Idno\Core\Idno::site()->db(), 'getVersions'])) {
                $versions = \Idno\Core\Idno::site()->db()->getVersions();

                $this->assertIsArray($versions, 'When versions are callable, getVersions should return all version data.');
            }
        }

        /**
         * Create an object.
         */
        public function testCreateObject()
        {
            // Verify
            $this->assertNotEmpty(self::$id);
            $this->assertIsString(self::$uuid);
            $this->assertIsString(self::$url);

            $this->validateObject(self::$object);
        }

        /**
         * Attempt to retrieve record by UUID.
         */
        public function testGetRecordByUUID()
        {
            $this->validateObject(
                \Idno\Core\Idno::site()->db()->rowToEntity(
                    \Idno\Core\Idno::site()->db()->getRecordByUUID(self::$uuid)
                )
            );
        }

        /**
         * Attempt to retrieve record by ID.
         */
        public function testGetRecord()
        {
            $this->validateObject(
                \Idno\Core\Idno::site()->db()->rowToEntity(
                    \Idno\Core\Idno::site()->db()->getRecord(self::$id)
                )
            );
        }

        /**
         * Attempt to get any object
         */
        public function testGetAnyRecord()
        {
            $arr = \Idno\Core\Idno::site()->db()->getAnyRecord();

            $this->assertNotEmpty($arr);
            $this->assertIsArray($arr);
            $obj = \Idno\Core\Idno::site()->db()->rowToEntity($arr);
            $this->assertIsObject($obj);
        }

        /**
         * Test getByID
         */
        public function testGetById()
        {
            $obj = \Idno\Entities\GenericDataItem::getByID(self::$id);

            $this->validateObject($obj);
        }

        /**
         * Test getByID
         */
        public function testGetByUUID()
        {
            $obj = \Idno\Entities\GenericDataItem::getByUUID(self::$uuid);

            $this->validateObject($obj);
        }

        public function testGetByURL()
        {
            $obj = \Idno\Entities\GenericDataItem::getByURL(self::$url);

            $this->validateObject($obj);
        }

        public function testGetByMetadata()
        {

            $null = \Idno\Entities\GenericDataItem::get(['variable1' => 'not']);
            $this->assertEmpty($null);

            $objs = \Idno\Entities\GenericDataItem::get(['variable1' => 'test']);
            $this->assertIsArray($objs, 'Should have returned an array of objects.');
            $this->validateObject($objs[0]);
        }

        public function testGetByMetadataMulti()
        {

            $null = \Idno\Entities\GenericDataItem::get(['variable1' => 'test', 'variable2' => 'not']);
            $this->assertEmpty($null, 'We should not have retrieved any entities.');

            $objs = \Idno\Entities\GenericDataItem::get(['variable1' => 'test', 'variable2' => 'test again']);
            $this->assertIsArray($objs, 'We should have retrieved entities.');
            $this->validateObject($objs[0]);
        }

        /* testing range queries – note: metadata variables are strored as TEXT in SQL backends */
        public function testGetByRange()
        {
            $search = array();
            $search['rangeVariable'] = array();
            $search['rangeVariable']['$lt'] = 'c';
            $search['rangeVariable']['$gt'] = 'a';

            $count = \Idno\Entities\GenericDataItem::countFromX('Idno\Entities\GenericDataItem', $search);
            $this->assertIsInt($count, 'A count of entities should be an integer.');
            $this->assertEquals($count, 1, '1 entity should match our query.');
        }

        public function testGetByRangeNoResults()
        {
            $search = array();
            $search['rangeVariable'] = array();
            $search['rangeVariable']['$lt'] = 'e';
            $search['rangeVariable']['$gt'] = 'c';

            $count = \Idno\Entities\GenericDataItem::countFromX('Idno\Entities\GenericDataItem', $search);
            $this->assertIsInt($count, 'A count of entities should be an integer.');
            $this->assertEquals($count, 0, 'No entities should match our query.');
        }

        public function testSearchShort()
        {
            $search = array();

            $search = \Idno\Core\Idno::site()->db()->createSearchArray("sear");

            $count = \Idno\Entities\GenericDataItem::countFromX('Idno\Entities\GenericDataItem', $search);
            $this->assertIsInt($count);
            $this->assertGreaterThan(0, $count);

            $feed = \Idno\Entities\GenericDataItem::getFromX('Idno\Entities\GenericDataItem', $search);
            $this->assertIsArray($feed, 'A feed should be an array.');
            $this->assertInstanceOf('\Idno\Entities\GenericDataItem', $feed[0], 'Items in the feed should be of type GenericDataItem.');
        }

        public function testSearchLong()
        {
            /**
             * Create couple of FTS objects, since MySQL FTS tables operate in natural language mode
            */
            $obj = new \Idno\Entities\GenericDataItem();
            $obj->setDatatype('UnitTestObject');
            $obj->setTitle("This is a test obj to get around MySQL natural language mode");
            $obj->variable1 = 'test';
            $obj->variable2 = 'test again';
            $id = $obj->save(true);

            $obj2 = new \Idno\Entities\GenericDataItem();
            $obj2->setDatatype('UnitTestObject');
            $obj2->setTitle("This is some other text because mysql is a pain.");
            $obj2->variable1 = 'test';
            $obj2->variable2 = 'test again';
            $id = $obj2->save(true);

            self::$fts_objects = [$obj, $obj2];

            $search = array();

            $search = \Idno\Core\Idno::site()->db()->createSearchArray("language");

            $count = \Idno\Entities\GenericDataItem::countFromX('Idno\Entities\GenericDataItem', $search);
            $this->assertIsInt($count, 'A count of entities should be an integer.');
            $this->assertGreaterThan(0, $count, 'We should have matched a non-zero number of entities.');

            $feed = \Idno\Entities\GenericDataItem::getFromX('Idno\Entities\GenericDataItem', $search);
            $this->assertIsArray($feed, 'A feed should be an array.');
            $this->assertInstanceOf('\Idno\Entities\GenericDataItem', $feed[0], 'The first item in the feed should be a GenericDataItem.');

            // Clean up
            if (static::$fts_objects) {
                foreach (static::$fts_objects as $obj) {
                    $obj->delete();
                }
            }
        }

        public function testCountObjects()
        {
            $cnt = \Idno\Entities\GenericDataItem::count(['variable1' => 'test']);

            $this->assertIsInt($cnt, 'A count of entities should be an array.');
            $this->assertGreaterThan(0, $cnt, 'We should have matched a non-zero number of entities.');
        }

        /**
         * Helper function to validate object.
         *
         * @param \Idno\Entities\GenericDataItem $obj the item a test retrieved, which must match the one saved in setUpBeforeClass()
         */
        protected function validateObject($obj)
        {

            $this->assertInstanceOf('\Idno\Entities\GenericDataItem', $obj);

            $this->assertEquals("" . self::$object->getID(), "" . $obj->getID(), 'The object should have a matching ID.');
            $this->assertEquals("" . self::$id, "" . $obj->getID(), 'The object should have a matching ID.');
            $this->assertEquals(self::$uuid, $obj->getUUID(), 'getUUD() should return the object UUID.');
            $this->assertEquals(self::$url, $obj->getUrl(), 'getURL() should return the object URL.');
        }

        /** Deletes the items the tests saved. */
        public static function tearDownAfterClass():void
        {
            if (self::$object) {
                self::$object->delete();
            }
            if (self::$fts_objects) {
                foreach (self::$fts_objects as $obj) {
                    $obj->delete();
                }
            }
        }
    }
}

//  get by metadata, search

