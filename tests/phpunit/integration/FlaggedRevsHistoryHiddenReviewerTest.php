<?php
declare( strict_types=1 );

namespace MediaWiki\Extension\FlaggedRevs\Tests\Integration;

use FlaggableWikiPage;
use MediaWiki\Context\RequestContext;
use MediaWiki\Page\Article;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use MediaWikiIntegrationTestCase;
use RevisionReviewForm;

/**
 * @covers \FlaggedRevsUIHooks
 * @group Database
 */
class FlaggedRevsHistoryHiddenReviewerTest extends MediaWikiIntegrationTestCase {

	protected function setUp(): void {
		parent::setUp();
		$this->overrideConfigValues( [ 'FlaggedRevsProtection' => false ] );
		$this->setGroupPermissions( 'editor', 'review', true );
		$this->setGroupPermissions( 'sysop', 'hideuser', true );
		$this->setGroupPermissions( 'sysop', 'suppressrevision', true );
		$this->setGroupPermissions( 'autoconfirmed', 'autoreview', false );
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

	private function getAnonHistoryHtml( Title $title ): string {
		// The stable revision is cached in the page instance
		FlaggableWikiPage::getTitleInstance( $title )->clear();
		$context = new RequestContext();
		$context->setRequest( new FauxRequest( [ 'action' => 'history' ] ) );
		$context->setTitle( $title );
		$context->setUser( $this->getServiceContainer()->getUserFactory()->newAnonymous( '192.0.2.1' ) );
		$article = Article::newFromTitle( $title, $context );
		$this->getServiceContainer()->getActionFactory()
			->getAction( 'history', $article, $context )
			->show();
		return $context->getOutput()->getHTML();
	}

	public function testManualReviewerNameIsHiddenInHistory(): void {
		$title = Title::makeTitle( NS_MAIN, 'FlaggedRevsHistoryHiddenReviewer' );
		$revId = $this->editPage( $title, 'content', '', NS_MAIN, $this->getTestUser()->getUser() )
			->getNewRevision()
			->getId();
		$reviewer = $this->getMutableTestUser( [ 'editor' ] )->getUser();
		$form = new RevisionReviewForm( $reviewer );
		$form->setTitle( $title );
		$form->setOldId( $revId );
		$form->setAction( RevisionReviewForm::ACTION_APPROVE );
		$form->setTag( 1 );
		$form->bypassValidationKey();
		$form->ready();
		$this->assertTrue( $form->submit() );

		$this->assertStringContainsString( $reviewer->getName(), $this->getAnonHistoryHtml( $title ) );

		$this->hideUser( $reviewer );
		$this->assertStringNotContainsString( $reviewer->getName(), $this->getAnonHistoryHtml( $title ) );
	}
}
