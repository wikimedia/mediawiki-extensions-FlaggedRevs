<?php
declare( strict_types=1 );

namespace MediaWiki\Extension\FlaggedRevs\Tests\Integration;

use FlaggedRevision;
use MediaWiki\Logging\LogPage;
use MediaWiki\Permissions\Authority;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Tests\Api\ApiTestCase;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use RevisionReviewForm;
use Wikimedia\Rdbms\IDBAccessObject;

/**
 * @covers \FlaggedRevsApiHooks
 * @group API
 * @group Database
 */
class FlaggedRevsApiHooksTest extends ApiTestCase {

	protected function setUp(): void {
		parent::setUp();
		$this->overrideConfigValues( [ 'FlaggedRevsProtection' => false ] );
		$this->setGroupPermissions( 'editor', 'review', true );
		// A hideuser block also suppresses the blocked user's log entries
		$this->setGroupPermissions( 'sysop', 'hideuser', true );
		$this->setGroupPermissions( 'sysop', 'suppressrevision', true );
		$this->setGroupPermissions( 'autoconfirmed', 'autoreview', false );
	}

	private function review( Title $title, int $revId, User $reviewer, string $action ): void {
		$form = new RevisionReviewForm( $reviewer );
		$form->setTitle( $title );
		$form->setOldId( $revId );
		$form->setAction( $action );
		$form->setTag( 1 );
		$form->bypassValidationKey();
		$form->ready();
		$this->assertTrue( $form->submit() );
	}

	/**
	 * @return array{0: int, 1: User, 2: Title} Reviewed revision ID, its reviewer and the page
	 */
	private function createReviewedRevision(): array {
		$title = Title::makeTitle( NS_MAIN, 'FlaggedRevsApiHooksTest' . wfRandomString( 8 ) );
		$revId = $this->editPage( $title, 'content', '', NS_MAIN, $this->getTestUser()->getUser() )
			->getNewRevision()
			->getId();

		$reviewer = $this->getMutableTestUser( [ 'editor' ] )->getUser();
		$this->review( $title, $revId, $reviewer, RevisionReviewForm::ACTION_APPROVE );

		return [ $revId, $reviewer, $title ];
	}

	private function hideUser( User $user ): void {
		$status = $this->getServiceContainer()->getBlockUserFactory()->newBlockUser(
			$user,
			$this->getTestSysop()->getAuthority(),
			'infinity',
			'Test',
			[ 'isHideUser' => true ]
		)->placeBlock();
		$this->assertStatusGood( $status );
	}

	private function suppressReviewLogUser( int $revId, ?User $performer = null ): void {
		$dbw = $this->getDb();
		$qb = $dbw->newSelectQueryBuilder()
			->select( 'ls_log_id' )
			->from( 'log_search' )
			->join( 'logging', null, 'ls_log_id=log_id' )
			->join( 'actor', null, 'actor_id=log_actor' )
			->where( [ 'log_type' => 'review', 'ls_field' => 'rev_id', 'ls_value' => (string)$revId ] );
		if ( $performer ) {
			$qb->andWhere( [ 'actor_user' => $performer->getId() ] );
		}
		$logIds = $qb->caller( __METHOD__ )->fetchFieldValues();
		$this->assertNotEmpty( $logIds );
		$dbw->newUpdateQueryBuilder()
			->update( 'logging' )
			->set( [ 'log_deleted' => LogPage::DELETED_USER ] )
			->where( [ 'log_id' => $logIds ] )
			->caller( __METHOD__ )
			->execute();
	}

	private function clearReviewLogSuppression(): void {
		$this->getDb()->newUpdateQueryBuilder()
			->update( 'logging' )
			->set( [ 'log_deleted' => 0 ] )
			->where( [ 'log_type' => 'review' ] )
			->caller( __METHOD__ )
			->execute();
	}

	private function deleteRevisionUser( int $revId ): void {
		$this->getDb()->newUpdateQueryBuilder()
			->update( 'revision' )
			->set( [ 'rev_deleted' => RevisionRecord::DELETED_USER ] )
			->where( [ 'rev_id' => $revId ] )
			->caller( __METHOD__ )
			->execute();
	}

	/**
	 * @param int $revId
	 * @param Authority $performer
	 * @param string $prop
	 * @return array{0: array, 1: string} The flagged data of the revision and the cache mode
	 */
	private function queryFlagged( int $revId, Authority $performer, string $prop = 'revisions' ): array {
		[ $result, , , $main ] = $this->doApiRequest( [
			'action' => 'query',
			'prop' => $prop,
			'revids' => $revId,
			'rvprop' => 'ids|flagged',
		], null, true, $performer );

		$page = reset( $result['query']['pages'] );
		$this->assertArrayHasKey( 'flagged', $page['revisions'][0] );
		return [ $page['revisions'][0]['flagged'], $main->getCacheMode() ];
	}

	private function getAnon() {
		return $this->getServiceContainer()->getUserFactory()->newAnonymous( '192.0.2.1' );
	}

	public function testShowsReviewerName(): void {
		[ $revId, $reviewer ] = $this->createReviewedRevision();

		[ $flagged, $cacheMode ] = $this->queryFlagged( $revId, $this->getAnon() );

		$this->assertSame( $reviewer->getName(), $flagged['user'] );
		$this->assertArrayNotHasKey( 'userhidden', $flagged );
		$this->assertNotSame( 'private', $cacheMode );
	}

	public function testHidesHiddenReviewerFromAnon(): void {
		[ $revId, $reviewer ] = $this->createReviewedRevision();
		$this->hideUser( $reviewer );

		[ $flagged, $cacheMode ] = $this->queryFlagged( $revId, $this->getAnon() );

		$this->assertArrayNotHasKey( 'user', $flagged );
		$this->assertTrue( $flagged['userhidden'] );
		$this->assertNotSame( 'private', $cacheMode );
	}

	public function testHidesReviewerWithOnlyHideuserBlock(): void {
		[ $revId, $reviewer ] = $this->createReviewedRevision();
		$this->hideUser( $reviewer );
		$this->clearReviewLogSuppression();

		[ $flagged ] = $this->queryFlagged( $revId, $this->getAnon() );

		$this->assertArrayNotHasKey( 'user', $flagged );
		$this->assertArrayNotHasKey( 'userhidden', $flagged );
	}

	public function testShowsHiddenReviewerWithHideuserRight(): void {
		[ $revId, $reviewer ] = $this->createReviewedRevision();
		$this->hideUser( $reviewer );
		// Only the hideuser block marks the reviewer as hidden
		$this->clearReviewLogSuppression();

		$this->setGroupPermissions( 'hideonly', 'hideuser', true );
		$performer = $this->getMutableTestUser( [ 'hideonly' ] )->getUser();
		[ $flagged, $cacheMode ] = $this->queryFlagged( $revId, $performer );

		$this->assertSame( $reviewer->getName(), $flagged['user'] );
		$this->assertTrue( $flagged['userhidden'] );
		// Without revision deletion rights, only our APIAfterExecute hook makes this private
		$this->assertSame( 'private', $cacheMode );
	}

	public function testHidesReviewerWhenReviewLogUserIsSuppressed(): void {
		[ $revId ] = $this->createReviewedRevision();
		$this->suppressReviewLogUser( $revId );

		[ $flagged ] = $this->queryFlagged( $revId, $this->getAnon() );

		$this->assertArrayNotHasKey( 'user', $flagged );
		$this->assertTrue( $flagged['userhidden'] );
	}

	public function testShowsReviewerWhenReviewLogUserIsSuppressedAndRequesterCanSee(): void {
		[ $revId, $reviewer ] = $this->createReviewedRevision();
		$this->suppressReviewLogUser( $revId );

		[ $flagged, $cacheMode ] = $this->queryFlagged( $revId, $this->getTestSysop()->getAuthority() );

		$this->assertSame( $reviewer->getName(), $flagged['user'] );
		$this->assertTrue( $flagged['userhidden'] );
		$this->assertSame( 'private', $cacheMode );
	}

	public function testKeepsReviewerNameWhenAnotherPerformerLogIsSuppressed(): void {
		[ $revId, $alice, $title ] = $this->createReviewedRevision();
		$bob = $this->getMutableTestUser( [ 'editor' ] )->getUser();
		$this->review( $title, $revId, $bob, RevisionReviewForm::ACTION_UNAPPROVE );
		$this->review( $title, $revId, $alice, RevisionReviewForm::ACTION_APPROVE );
		$this->suppressReviewLogUser( $revId, $bob );

		[ $flagged, $cacheMode ] = $this->queryFlagged( $revId, $this->getAnon() );

		$this->assertSame( $alice->getName(), $flagged['user'] );
		$this->assertArrayNotHasKey( 'userhidden', $flagged );
		$this->assertNotSame( 'private', $cacheMode );
	}

	public function testMarksRestrictedReviewLogAsSuppressed(): void {
		[ $revId ] = $this->createReviewedRevision();
		$this->suppressReviewLogUser( $revId );
		$this->getDb()->newUpdateQueryBuilder()
			->update( 'logging' )
			->set( [ 'log_deleted' => LogPage::DELETED_USER | LogPage::DELETED_RESTRICTED ] )
			->where( [ 'log_type' => 'review' ] )
			->caller( __METHOD__ )
			->execute();

		[ $flagged ] = $this->queryFlagged( $revId, $this->getAnon() );
		$this->assertArrayNotHasKey( 'user', $flagged );
		$this->assertTrue( $flagged['suppressed'] );

		$this->setGroupPermissions( 'deleter', 'deletedhistory', true );
		$deleter = $this->getMutableTestUser( [ 'deleter' ] )->getUser();
		[ $flagged ] = $this->queryFlagged( $revId, $deleter );
		$this->assertArrayNotHasKey( 'user', $flagged, 'deletedhistory is not enough' );

		[ $flagged ] = $this->queryFlagged( $revId, $this->getTestSysop()->getAuthority() );
		$this->assertArrayHasKey( 'user', $flagged );
	}

	public function testHidesAutoReviewerWhenRevisionUserIsDeleted(): void {
		$this->setGroupPermissions( 'autoreviewer', 'autoreview', true );
		$editor = $this->getMutableTestUser( [ 'autoreviewer' ] )->getUser();
		$title = Title::makeTitle( NS_MAIN, 'FlaggedRevsApiHooksTest' . wfRandomString( 8 ) );
		$revId = $this->editPage( $title, 'content', '', NS_MAIN, $editor )->getNewRevision()->getId();
		$this->assertNotNull( FlaggedRevision::newFromTitle( $title, $revId, IDBAccessObject::READ_LATEST ) );
		$this->deleteRevisionUser( $revId );

		[ $flagged ] = $this->queryFlagged( $revId, $this->getAnon() );
		$this->assertArrayNotHasKey( 'user', $flagged );
		$this->assertTrue( $flagged['userhidden'] );

		[ $flagged ] = $this->queryFlagged( $revId, $this->getTestSysop()->getAuthority() );
		$this->assertSame( $editor->getName(), $flagged['user'] );
	}

	public function testKeepsReviewerNameWhenOnlyAuthorIsDeleted(): void {
		[ $revId, $reviewer ] = $this->createReviewedRevision();
		$this->deleteRevisionUser( $revId );

		[ $flagged ] = $this->queryFlagged( $revId, $this->getAnon() );

		$this->assertSame( $reviewer->getName(), $flagged['user'] );
		$this->assertArrayNotHasKey( 'userhidden', $flagged );
	}

	public function testRevealedReviewerKeepsResponsePrivateWithOtherModules(): void {
		[ $revId ] = $this->createReviewedRevision();
		$this->suppressReviewLogUser( $revId );

		[ , $cacheMode ] = $this->queryFlagged(
			$revId, $this->getTestSysop()->getAuthority(), 'revisions|info'
		);

		$this->assertSame( 'private', $cacheMode );
	}

	public function testPrivateCacheModeDoesNotLeakIntoLaterRequests(): void {
		[ $revId ] = $this->createReviewedRevision();
		$this->suppressReviewLogUser( $revId );
		$sysop = $this->getTestSysop()->getAuthority();

		[ , $cacheMode ] = $this->queryFlagged( $revId, $sysop );
		$this->assertSame( 'private', $cacheMode );

		[ , , , $main ] = $this->doApiRequest(
			[ 'action' => 'query', 'meta' => 'siteinfo' ], null, true, $this->getAnon()
		);
		$this->assertNotSame( 'private', $main->getCacheMode() );
	}
}
