import { test, expect, type Browser, type Page, type Route } from "@playwright/test";
import AxeBuilder from "@axe-core/playwright";
import { base, deleteLater, deletePublished, fromOpenEditor, logIn, openEditor, postId, publish, skipReason } from "./helpers";

const COLOURS = "BLACK BLUE GREEN CYAN RED PURPLE BROWN LTGRAY DKGRAY LTBLUE LTGREEN LTCYAN LTRED LTPURPLE YELLOW WHITE".split( " " );
const FIELD = "dolpress_e2e";

test.skip( ! base || ! postId, skipReason );

test.beforeEach( async ( { page } ) => {
	await logIn( page );
	page.on( "dialog", ( dialog ) => void dialog.accept() );
} );

test.afterEach( ( { page } ) => deletePublished( page ) );

const source = ( page: Page ) => page.locator( "#dolpress-source" );

test( "command palette finds, builds and inserts a command from the keyboard", async ( { page } ) => {
	await openEditor( page, postId );
	await source( page ).fill( "" );
	await page.locator( "[data-action=palette]" ).click();

	// Everything needed is on screen without scrolling past 50 commands.
	await expect( page.locator( "[data-insert]" ) ).toBeInViewport();

	const search = page.locator( "#dp-command-search" );
	const selected = page.locator( '.dp-cmd-list [aria-selected="true"]' );
	await search.fill( "link" );
	await expect( selected ).toHaveAttribute( "data-code", "LK" );
	await search.press( "ArrowDown" );
	await expect( selected ).not.toHaveAttribute( "data-code", "LK" );
	await search.press( "ArrowUp" );
	await expect( selected ).toHaveAttribute( "data-code", "LK" );
	await search.fill( "image" );
	await expect( selected ).toHaveAttribute( "data-code", "IM" );

	// A required field is asked for instead of inserting a broken command.
	await search.press( "Enter" );
	const id = page.locator( '.dp-cmd-form [data-arg="ID"]' );
	await expect( id ).toBeFocused();
	await id.fill( "12" );
	await id.press( "Enter" );
	await expect( page.locator( ".dp-modal" ) ).toBeHidden();
	await expect( source( page ) ).toHaveValue( "$IM,ID=12$" );
	await expect( source( page ) ).toBeFocused();
} );

test( "choosing a command with the mouse keeps the keyboard where it was", async ( { page } ) => {
	await openEditor( page, postId );
	await page.locator( "[data-action=palette]" ).click();
	await page.locator( '.dp-cmd-list [data-code="HR"]' ).click();
	await expect( page.locator( "#dp-command-search" ) ).toBeFocused();
	await page.locator( "#dp-command-search" ).fill( "zzzz" );
	await expect( page.locator( ".dp-empty" ) ).toBeVisible();
	await page.locator( "#dp-command-search" ).fill( "" );

	const results = await new AxeBuilder( { page } ).include( ".dp-modal" ).analyze();
	expect( results.violations ).toEqual( [] );
} );

test( "typing is not read out by the status bar", async ( { page } ) => {
	await openEditor( page, postId );
	await expect( page.locator( ".dp-status" ) ).not.toHaveAttribute( "role", "status" );
	await source( page ).fill( "one\ntwo" );
	await source( page ).click( { position: { x: 30, y: 20 } } );
	await expect( page.locator( '[data-stat="cursor"]' ) ).toContainText( "1" );
} );

test( "a listed problem takes the author to its place in the source", async ( { page } ) => {
	await openEditor( page, postId );
	await source( page ).fill( "fine" );
	await expect( page.locator( ".dp-diags" ) ).toBeHidden();
	await source( page ).fill( "fine\nthen $1$ here" );
	const problem = page.locator( ".dp-diags button" ).first();
	await expect( problem ).toBeVisible();
	await problem.click();
	await expect( source( page ) ).toBeFocused();
	expect( await source( page ).evaluate( ( el: HTMLTextAreaElement ) => el.selectionStart ) ).toBe( 10 );
} );

test( "every colour is readable in the preview and on the page, at any width", async ( { page } ) => {
	const swatches = COLOURS.map( ( c ) => `$FG,${ c }$text ${ c }$FG$ $BG,${ c }$on ${ c }$BG$` ).join( "$CR$\n" );
	const headings = '$TX,"Main part",H=2$$TX,"Detail",H=3$$FG,BLUE$$TX,"Blue part",H=4$$FG$';
	const deep = '$CR$\n$LM,60$A deep left margin$LM,0$$CR$\n$DA,"A long label",KEY="x"$';
	const id = await publish( page, `${ headings }${ swatches }${ deep }$CR$\n$WC,MODE="form"$` );

	await openEditor( page, id, "split" );
	await expect( page.locator( ".dp-rendered .dolpress-document" ) ).toContainText( "text WHITE" );
	expect( ( await new AxeBuilder( { page } ).include( ".dp-shell" ).analyze() ).violations ).toEqual( [] );

	await page.setViewportSize( { width: 360, height: 740 } );
	await page.goto( `${base}/?p=${id}` );
	await expect( page.locator( ".dolpress-document" ).getByRole( "heading", { level: 2, name: "Main part" } ) ).toBeVisible();
	expect( ( await new AxeBuilder( { page } ).include( ".dolpress-document" ).analyze() ).violations ).toEqual( [] );
	// Many themes are not quite white, or not quite black. The comment form has the colours of the theme.
	for ( const [ scheme, background ] of [ [ "light", "#fff" ], [ "light", "#f0f0f0" ], [ "light", "#f5efe0" ], [ "dark", "#000" ], [ "dark", "#222" ] ] ) {
		await page.addStyleTag( { content: `html { color-scheme: ${ scheme }; } body { background: ${ background } !important; color: ${ scheme === "dark" ? "#fff" : "#000" } !important; }` } );
		const { violations } = await new AxeBuilder( { page } ).include( ".dolpress-document" ).exclude( ".dolpress-wc-form" ).analyze();
		expect( violations.flatMap( ( { id, nodes } ) => nodes.map( ( node ) => `${ id }: ${ node.target } ${ node.any[ 0 ]?.data?.contrastRatio ?? "" }` ) ), `on ${ background }` ).toEqual( [] );
	}
	expect( await page.evaluate( () => document.documentElement.scrollWidth - document.documentElement.clientWidth ) ).toBeLessThanOrEqual( 0 );
} );

test( "on right-to-left sites commands stay in order and trees are indented", async ( { page } ) => {
	const id = await publish( page, '$TR,"Branch"$$ID,2$Body$ID,-2$' );
	await openEditor( page, id );
	// Each line takes the direction of its own first letter: Latin commands do not get shuffled.
	await expect( source( page ) ).toHaveCSS( "unicode-bidi", "plaintext" );

	await page.goto( `${base}/?p=${id}` );
	for ( const dir of [ "ltr", "rtl" ] ) {
		await page.evaluate( ( value ) => { document.documentElement.dir = value; }, dir );
		await page.locator( ".dolpress-tr" ).evaluate( ( el: HTMLDetailsElement ) => { el.open = true; } );
		const indent = await page.locator( ".dolpress-tr" ).evaluate( ( tree, rtl ) => {
			const text = document.createRange();
			text.selectNodeContents( tree.querySelector( ".dolpress-tr__body" ) as Element );
			const [ outer, inner ] = [ tree.getBoundingClientRect(), text.getClientRects()[ text.getClientRects().length - 1 ] ];
			return rtl ? outer.right - inner.right : inner.left - outer.left;
		}, dir === "rtl" );
		expect( indent, dir ).toBeGreaterThan( 8 );
	}
} );

test( "a playing song can be stopped", async ( { page } ) => {
	const id = await publish( page, '$SO,"Scale",A="4wCDEFGAB"$' );
	await page.goto( `${base}/?p=${id}` );
	const song = page.locator( ".dolpress-so" );
	await expect( song ).toHaveAttribute( "aria-pressed", "false" );
	await song.click();
	await expect( song ).toHaveAttribute( "aria-pressed", "true" );
	await song.click();
	await expect( song ).toHaveAttribute( "aria-pressed", "false" );
} );

/** Runs a callback while FIELD is on the allowed list. */
async function withAllowedField( page: Page, run: () => Promise<void> ): Promise<void> {
	const allow = async ( edit: ( keys: string[] ) => string[] ) => {
		await page.goto( `${base}/wp-admin/options-general.php?page=dolpress` );
		const keys = page.locator( "#dolpress_allowed_meta_keys" );
		await keys.fill( edit( ( await keys.inputValue() ).split( /\s+/ ).filter( Boolean ) ).join( "\n" ) );
		await Promise.all( [ page.waitForURL( /settings-updated/ ), page.locator( "#submit" ).click() ] );
	};
	await allow( ( keys ) => [ ...keys.filter( ( key ) => key !== FIELD ), FIELD ] );
	try {
		await run();
	} finally {
		await allow( ( keys ) => keys.filter( ( key ) => key !== FIELD ) );
	}
}

test( "saving a field is confirmed on screen and keeps the exact text", async ( { page } ) => {
	await withAllowedField( page, async () => {
		const id = await publish( page, `$DA,"Folder",KEY="${ FIELD }"$ $BT,"Store it",ACTION="submit-form"$` );
		for ( const [ button, text ] of [ [ ".dolpress-form__submit", "C:\\temp" ], [ ".dolpress-bt", "D:\\new" ] ] ) {
			await page.goto( `${base}/?p=${id}` );
			await page.getByLabel( "Folder" ).fill( text );
			await page.locator( button ).click();
			await expect( page.locator( ".dolpress-status", { hasText: "Saved." } ) ).toBeVisible();
			await page.reload();
			await expect( page.getByLabel( "Folder" ) ).toHaveValue( text );
		}
	} );
} );

test( "fields can be saved from the editor preview", async ( { page } ) => {
	await withAllowedField( page, async () => {
		const id = await publish( page, `$DA,"Folder",KEY="${ FIELD }"$` );
		await openEditor( page, id, "rendered" );
		await expect( source( page ) ).toBeHidden();
		const field = page.locator( ".dp-rendered" ).getByLabel( "Folder" );
		await field.fill( "from preview" );
		// Nothing changed in the source, so nothing may redraw the preview.
		await page.waitForTimeout( 1500 );
		await expect( field ).toHaveValue( "from preview" );
		const request = page.waitForRequest( ( r ) => r.method() === "POST" && /v1(\/|%2F)form/.test( r.url() ) );
		await page.locator( ".dp-rendered .dolpress-form__submit" ).click();
		// The preview sits inside WordPress's post form: send none of its fields.
		expect( ( await request ).postDataJSON().values ).toEqual( { [ FIELD ]: "from preview" } );
		await expect( page.locator( ".dolpress-status", { hasText: "Saved." } ) ).toBeVisible();
		await page.goto( `${base}/?p=${id}` );
		await expect( page.getByLabel( "Folder" ) ).toHaveValue( "from preview" );
	} );
} );

/** The editor of WordPress: blocks, or the classic one on sites that chose it. */
async function expectOwnEditor( page: Page ): Promise<void> {
	await expect( page.locator( "body.block-editor-page, #wp-content-editor-container" ) ).toHaveCount( 1 );
	await expect( page.locator( ".dp-shell" ) ).toHaveCount( 0 );
}

test( "posts written with blocks keep their editor and can be opened in DolPress", async ( { page } ) => {
	const id = await publish( page, "<!-- wp:paragraph --><p>Written before DolPress</p><!-- /wp:paragraph -->" );
	await page.goto( `${base}/?p=${id}` );
	await expect( page.locator( "p", { hasText: "Written before DolPress" } ).first() ).toBeVisible();
	await page.goto( `${base}/wp-admin/post.php?post=${id}&action=edit` );
	await expectOwnEditor( page );
	await page.goto( `${base}/wp-admin/post.php?post=${id}&action=edit&dolpress_open=1` );
	await expect( page.locator( ".dp-shell" ) ).toBeVisible();
} );

test( "settings page has no detectable accessibility violations and saves unticked boxes", async ( { page } ) => {
	const url = `${base}/wp-admin/options-general.php?page=dolpress`;
	await page.goto( url );
	expect( ( await new AxeBuilder( { page } ).include( ".wrap" ).analyze() ).violations ).toEqual( [] );
	const cache = page.locator( "#dolpress_cache_enabled" );
	for ( const on of [ false, true ] ) {
		await cache.setChecked( on );
		await Promise.all( [ page.waitForURL( /settings-updated/ ), page.locator( "#submit" ).click() ] );
		await page.goto( url );
		expect( await cache.isChecked() ).toBe( on );
	}
} );

/** Clicks Update and waits for WordPress to confirm it. */
async function update( page: Page ): Promise<void> {
	await Promise.all( [ page.waitForURL( /[?&]message=/ ), page.locator( "#publish" ).click() ] );
}

test( "a new post saves as a draft, with its title and no false conflict", async ( { page } ) => {
	const title = `DolPress draft ${ Date.now() }`;
	await page.goto( `${base}/wp-admin/post-new.php` );
	await page.locator( "#dp-tab-source" ).click();
	await page.locator( "#title" ).fill( title );
	const autosave = page.waitForResponse( ( r ) => r.request().method() === "POST" && decodeURIComponent( r.url() ).includes( "/autosaves" ) );
	await source( page ).fill( "First words" );
	await autosave;
	await expect( page.locator( ".dp-conflict" ) ).toBeHidden();

	// A change to the title alone must be saved too.
	await page.locator( "#title" ).fill( `${title} b` );
	await expect( page.locator( '[data-stat="save"]' ) ).toHaveText( "Unsaved changes" );
	await source( page ).press( "ControlOrMeta+s" );
	await expect( page.locator( '[data-stat="save"]' ) ).toHaveText( "Saved" );

	await page.goto( `${base}/wp-admin/edit.php?post_status=draft&post_type=post` );
	const row = page.locator( "#the-list tr", { hasText: `${title} b` } );
	await expect( row ).toHaveCount( 1 );
	await row.hover();
	await row.locator( ".submitdelete" ).click();
} );

test( "a comment form in the preview does not block Update", async ( { page } ) => {
	const id = await publish( page, '$TX,"Talk"$ $WC,MODE="form"$' );
	await openEditor( page, id, "rendered" );
	await expect( page.locator( ".dp-rendered textarea" ) ).toBeVisible();
	await page.locator( "#dp-tab-source" ).click();
	await source( page ).fill( '$TX,"Changed"$ $WC,MODE="form"$' );
	await update( page );
	await page.goto( `${base}/?p=${id}` );
	await expect( page.locator( ".dolpress-document" ) ).toContainText( "Changed" );
} );

test( "comment forms in a document leave the form of the theme usable", async ( { browser, page } ) => {
	const id = await publish( page, '$WC,MODE="form"$ $WC,MODE="form"$' );
	await fromOpenEditor( page, { path: "/wp/v2/comments", method: "POST", data: { post: id, content: "First words" } } );
	const context = await browser.newContext();
	const visitor = await context.newPage();
	await visitor.goto( `${base}/?p=${id}` );
	const own = visitor.locator( ".dolpress-document form" ).first();
	const second = visitor.locator( ".dolpress-document form" ).last();
	const theme = visitor.locator( "form.comment-form" ).last();
	await expect( visitor.locator( "form.comment-form" ) ).toHaveCount( 3 );

	const twice = await visitor.locator( "[id]" ).evaluateAll( ( all ) => all.map( ( { id: name } ) => name ).filter( ( name, i, names ) => names.indexOf( name ) !== i ) );
	expect( twice ).toEqual( [] );
	await expect( visitor.getByRole( "link", { name: "Cancel reply" } ) ).toHaveCount( 0 );
	for ( const form of [ own, second, theme ] ) {
		for ( const field of await form.locator( "textarea:visible, input:visible:not([type=submit])" ).all() ) {
			expect( await field.evaluate( ( el: HTMLInputElement ) => el.labels?.length ), await field.getAttribute( "name" ) || "" ).toBe( 1 );
		}
		await form.getByText( "Comment", { exact: false } ).and( form.locator( "label" ) ).first().click();
		await expect( form.locator( "textarea" ) ).toBeFocused();
		await expect( form.locator( "input[name=email]" ) ).toHaveAccessibleDescription( /will not be published/ );
	}

	// WordPress adds a script to the forms of administrators.
	await page.goto( `${base}/?p=${id}` );
	for ( const reader of [ visitor, page ] ) {
		expect( await reader.locator( ".dolpress-document" ).innerText() ).not.toMatch( /document\.|function/ );
	}

	// Replying moves the form of the theme into the comments, and cancelling puts it back.
	const comments = visitor.locator( "ol", { has: visitor.locator( ".comment-reply-link" ) } );
	await comments.locator( ".comment-reply-link" ).click();
	await expect( comments.locator( "textarea" ) ).toBeFocused();
	await expect( own.locator( "textarea" ) ).toHaveCount( 1 );
	await visitor.locator( "#cancel-comment-reply-link" ).click();
	await expect( comments.locator( "textarea" ) ).toHaveCount( 0 );

	await own.locator( "textarea" ).fill( "Written in the document" );
	await own.locator( "input[name=author]" ).fill( "Visitor" );
	await own.locator( "input[name=email]" ).fill( "visitor@example.org" );
	const sent = visitor.waitForRequest( ( request ) => request.method() === "POST" );
	await own.locator( "input[type=submit]" ).click();
	expect( Object.fromEntries( new URLSearchParams( ( await sent ).postData() || "" ) ) ).toMatchObject( { comment: "Written in the document", author: "Visitor", comment_post_ID: String( id ) } );
	await context.close();
} );

test( "prose without commands looks the same to visitors as in the preview", async ( { page } ) => {
	for ( const save of [ "button", "keyboard" ] ) {
		const id = await publish( page, "Plain words" );
		await openEditor( page, id );
		await source( page ).fill( "It costs $$5" );
		if ( save === "button" ) await update( page );
		else {
			await source( page ).press( "ControlOrMeta+s" );
			await expect( page.locator( '[data-stat="save"]' ) ).toHaveText( "Saved" );
		}
		await page.goto( `${base}/?p=${id}` );
		await expect( page.locator( ".dolpress-document" ) ).toHaveText( "It costs $5" );
	}
} );

test( "a listed problem is found in posts saved with Windows line endings", async ( { page } ) => {
	const id = await publish( page, "é 😀\r\ntwo$CR$\r\nthen 😀 $1$" );
	for ( const view of [ "source", "split" ] as const ) {
		await openEditor( page, id, view );
		if ( view === "split" ) await expect( page.locator( ".dp-rendered .dolpress-document" ) ).toBeVisible();
		await page.locator( ".dp-diags button" ).first().click();
		expect( await source( page ).evaluate( ( el: HTMLTextAreaElement ) => el.value.slice( el.selectionStart, el.selectionStart + 3 ) ) ).toBe( "$1$" );
	}
} );

/** Someone else changes the post while it is open here. */
async function colleague( page: Page, id: number, data: Record<string, string> ): Promise<void> {
	await page.waitForTimeout( 1100 ); // WordPress stores whole seconds.
	await fromOpenEditor( page, { path: `/wp/v2/posts/${id}`, method: "POST", data } );
}
const titleOf = async ( page: Page, id: number ) =>
	( await fromOpenEditor<{ title: { raw: string } }>( page, { path: `/wp/v2/posts/${id}?context=edit` } ) ).title.raw;
const saveState = ( page: Page ) => page.locator( '[data-stat="save"]' );

test( "saving never overwrites a title someone else changed", async ( { page } ) => {
	const id = await publish( page, '$TX,"Shared"$' );
	await openEditor( page, id );

	// Their new title, nothing changed here: keep theirs and show it.
	// WordPress stores "&" like this for authors who may not use any HTML.
	await colleague( page, id, { title: "Theirs &amp; ours" } );
	await source( page ).press( "ControlOrMeta+s" );
	await expect( page.locator( "#title" ) ).toHaveValue( "Theirs & ours" );
	expect( await titleOf( page, id ) ).toBe( "Theirs &amp; ours" );

	// Both changed the title: ask.
	await colleague( page, id, { title: "Theirs again" } );
	await page.locator( "#title" ).fill( "Mine" );
	await source( page ).press( "ControlOrMeta+s" );
	await expect( page.locator( ".dp-conflict" ) ).toBeVisible();
	expect( await titleOf( page, id ) ).toBe( "Theirs again" );

	// "Load the latest version" loads the title as well.
	await page.locator( "[data-conflict=load]" ).click();
	await expect( page.locator( "#title" ) ).toHaveValue( "Theirs again" );
	await expect( page.locator( "#dp-recover-text" ) ).toHaveValue( /Mine/ );
} );

test( "a version someone else restored is not overwritten", async ( { page } ) => {
	const id = await publish( page, '$TX,"One"$' );
	await openEditor( page, id );
	await source( page ).fill( '$TX,"Two"$' );
	await source( page ).press( "ControlOrMeta+s" );
	await expect( saveState( page ) ).toHaveText( "Saved" );
	await colleague( page, id, { content: '$TX,"One"$' } );
	await source( page ).fill( '$TX,"Three"$' );
	await source( page ).press( "ControlOrMeta+s" );
	await expect( page.locator( ".dp-conflict" ) ).toBeVisible();
} );

test( "existing plain text keeps its paragraphs and its editor", async ( { page } ) => {
	const id = await publish( page, "First paragraph.\n\nSecond paragraph." );
	await page.goto( `${base}/wp-admin/post.php?post=${id}&action=edit` );
	await expectOwnEditor( page );
	await page.goto( `${base}/?p=${id}` );
	await expect( page.locator( "p", { hasText: /^Second paragraph\.$/ } ) ).toHaveCount( 1 );

	// Opening it in DolPress says what that means.
	await page.goto( `${base}/wp-admin/post.php?post=${id}&action=edit&dolpress_open=1` );
	await expect( page.locator( ".notice", { hasText: "written in another editor" } ) ).toBeVisible();
} );

/** Starts a post and returns its id. It is deleted with the published ones. */
async function newPost( page: Page, title: string, content: string ): Promise<number> {
	await page.goto( `${base}/wp-admin/post-new.php` );
	await page.locator( "#dp-tab-source" ).click();
	if ( title ) await page.locator( "#title" ).fill( title );
	await source( page ).fill( content );
	return deleteLater( Number( await page.locator( "#post_ID" ).inputValue() ) );
}
const postRoute = ( id: number ) => ( url: URL ) => decodeURIComponent( url.href ).includes( `/wp/v2/posts/${id}` );
const published = ( page: Page ) => page.locator( "#message", { hasText: "published" } );
const stored = ( page: Page, id: number ) =>
	fromOpenEditor<{ status: string; content: { raw: string } }>( page, { path: `/wp/v2/posts/${id}?context=edit` } );

// A save has two requests: a look for other people's changes, then the write.
for ( const phase of [ "GET", "POST" ] ) {
	test( `Publish pressed during the ${phase} of a save waits for it`, async ( { page } ) => {
		const id = await newPost( page, "DolPress publish during save", '$TX,"Quick"$' );
		const order: string[] = [];
		await page.route( postRoute( id ), async ( route ) => {
			const method = route.request().method();
			order.push( `${method} starts` );
			await new Promise( ( resolve ) => setTimeout( resolve, 1000 ) );
			const response = await route.fetch();
			order.push( `${method} ends` );
			await route.fulfill( { response } );
		} );
		page.on( "request", ( request ) => {
			if ( request.method() === "POST" && request.url().endsWith( "/wp-admin/post.php" ) ) order.push( "publish" );
		} );
		await source( page ).press( "ControlOrMeta+s" );
		await expect.poll( () => order ).toContain( `${phase} starts` );
		// Typing on does not end the save.
		await source( page ).pressSequentially( "!" );
		await page.locator( "#publish" ).click();
		await published( page ).waitFor();
		// Nothing is written yet during the GET, and the form holds it all.
		const written = phase === "POST" ? [ "POST starts", "POST ends" ] : [];
		expect( order.slice( 0, 3 + written.length ) ).toEqual( [ "GET starts", "GET ends", ...written, "publish" ] );
		await page.unrouteAll( { behavior: "ignoreErrors" } );
		const post = await stored( page, id );
		expect( [ post.status, post.content.raw ] ).toEqual( [ "publish", '$TX,"Quick"$!' ] );
	} );
}

test( "a save that hangs does not block Publish", async ( { page } ) => {
	const id = await newPost( page, "DolPress publish past a hanging save", '$TX,"Quick"$' );
	const hanging: Route[] = [];
	await page.route( postRoute( id ), ( route ) => void hanging.push( route ) );
	await source( page ).press( "ControlOrMeta+s" );
	await expect( saveState( page ) ).toHaveText( "Saving…" );
	await page.locator( "#save-post" ).click();
	await page.locator( "#publish" ).click(); // The last button counts.
	await published( page ).waitFor( { timeout: 20000 } );
	await Promise.all( hanging.map( ( route ) => route.abort().catch( () => {} ) ) );
	await page.unrouteAll( { behavior: "ignoreErrors" } );
} );

/** From inside the page: Playwright waits for the next one once Publish is pressed. */
const typeOnceSent = ( page: Page ) =>
	page.evaluate( () => {
		document.querySelector( "#post" )?.addEventListener( "submit", () =>
			setTimeout( () => {
				const box = document.querySelector<HTMLTextAreaElement>( "#dolpress-source" );
				box?.setRangeText( "?" );
				box?.dispatchEvent( new Event( "input", { bubbles: true } ) );
			}, 300 )
		);
	} );

test( "nothing else is saved once Publish was sent", async ( { page } ) => {
	// A save would still see the draft, and turn the post back into one.
	for ( const begun of [ false, true ] ) {
		const id = await newPost( page, "DolPress publish at once", '$TX,"Quick"$' );
		await expect( saveState( page ) ).toHaveText( "Autosaved", { timeout: 15000 } );
		const saves: Route[] = [];
		const sent: Route[] = [];
		await page.route( postRoute( id ), ( route ) => void saves.push( route ) );
		await page.route( "**/wp-admin/post.php", ( route ) => void sent.push( route ) );
		await typeOnceSent( page );
		if ( begun ) {
			await source( page ).fill( '$TX,"Quick, changed"$' );
			await expect.poll( () => saves.length, { timeout: 15000 } ).toBe( 1 );
			await page.locator( "#publish" ).click();
		} else {
			// In one go, however slow the browser is.
			await page.evaluate( () => {
				const box = document.querySelector<HTMLTextAreaElement>( "#dolpress-source" );
				box?.setRangeText( "!" );
				box?.dispatchEvent( new Event( "input", { bubbles: true } ) );
				document.querySelector<HTMLElement>( "#publish" )?.click();
			} );
		}
		await expect.poll( () => sent.length, { timeout: 20000 } ).toBe( 1 );
		await saves[ 0 ]?.continue();
		await page.waitForTimeout( 4000 );
		expect( saves.map( ( route ) => route.request().method() ) ).toEqual( begun ? [ "GET" ] : [] );
		await sent[ 0 ]?.continue();
		await published( page ).waitFor();
		await page.unrouteAll( { behavior: "ignoreErrors" } );
	}
} );

test( "a failed save of a published post is tried again, not only as an autosave", async ( { page } ) => {
	const id = await publish( page, '$TX,"Live"$' );
	await openEditor( page, id );
	await page.route( postRoute( id ), ( route ) => route.abort() );
	await source( page ).fill( '$TX,"Corrected"$' );
	await source( page ).press( "ControlOrMeta+s" );
	await expect( saveState( page ) ).toContainText( "Save failed" );
	await page.unrouteAll( { behavior: "ignoreErrors" } );
	await expect( saveState( page ) ).toHaveText( "Saved", { timeout: 40000 } );
	expect( ( await stored( page, id ) ).content.raw ).toBe( '$TX,"Corrected"$' );
} );

test( "text typed after a failed save does not go live by itself", async ( { page } ) => {
	const id = await publish( page, '$TX,"Live"$' );
	await openEditor( page, id );
	let failed: Route | undefined;
	await page.route( postRoute( id ), ( route ) => void ( failed = route ) );
	await source( page ).fill( '$TX,"Finished"$' );
	await source( page ).press( "ControlOrMeta+s" );
	await expect.poll( () => !! failed ).toBe( true );
	await source( page ).pressSequentially( " Half a sen" );
	await failed?.abort();
	await expect( saveState( page ) ).toContainText( "Save failed" );
	await page.unrouteAll( { behavior: "ignoreErrors" } );
	await expect( saveState( page ) ).toHaveText( "Autosaved", { timeout: 40000 } );
	expect( ( await stored( page, id ) ).content.raw ).toBe( '$TX,"Live"$' );
} );

test( "a save that cannot succeed is tried less and less often", async ( { page } ) => {
	const id = await publish( page, '$TX,"Live"$' );
	await page.clock.install();
	await openEditor( page, id );
	let tries = 0;
	await page.route( postRoute( id ), ( route ) => {
		tries++;
		return route.fulfill( { status: 403, json: { code: "forbidden", message: "No" } } );
	} );
	await source( page ).fill( '$TX,"Changed"$' );
	await source( page ).press( "ControlOrMeta+s" );
	for ( let quarter = 0; quarter < 40; quarter++ ) {
		await page.clock.fastForward( 15000 );
		await page.waitForTimeout( 150 );
	}
	expect( tries, "tries in ten minutes" ).toBeGreaterThan( 3 );
	expect( tries, "tries in ten minutes" ).toBeLessThan( 9 );
	await expect( saveState( page ) ).toHaveText( "Save failed, trying again" );
	await page.unrouteAll( { behavior: "ignoreErrors" } );
} );

test( "text typed just before an update that was stopped is not forgotten", async ( { page } ) => {
	const id = await publish( page, '$TX,"Live"$' );
	await page.clock.install();
	await openEditor( page, id );
	// The browser stays on the page, as after Esc.
	let sent = 0;
	await page.route( "**/wp-admin/post.php", ( route ) => {
		sent++;
		return route.fulfill( { status: 204 } );
	} );
	await source( page ).fill( '$TX,"Not sent"$' );
	await page.locator( "#publish" ).click();
	await expect.poll( () => sent ).toBe( 1 );
	await page.waitForTimeout( 500 );
	const warns = () => page.evaluate( () => ! window.dispatchEvent( new Event( "beforeunload", { cancelable: true } ) ) );
	expect( await warns() ).toBe( true );
	for ( let i = 0; i < 9; i++ ) {
		await page.clock.fastForward( 5000 );
		await page.waitForTimeout( 150 );
	}
	await expect( saveState( page ) ).toHaveText( "Autosaved" );
} );

test( "encoding a tag is a change of someone else like any other", async ( { page } ) => {
	const id = await publish( page, '$HC,"<b>x</b>"$' );
	await openEditor( page, id );
	await page.waitForTimeout( 1100 );
	await fromOpenEditor( page, { path: `/wp/v2/posts/${id}`, method: "POST", data: { content: '$HC,"&lt;b&gt;x&lt;/b&gt;"$' } } );
	await source( page ).press( "ControlOrMeta+s" );
	await expect( saveState( page ) ).toHaveText( "Save blocked: changed elsewhere" );
} );

test( "saving goes on after an update was stopped", async ( { page } ) => {
	const id = await publish( page, '$TX,"Live"$' );
	await openEditor( page, id );
	// As when the author presses Esc while the site is slow.
	await page.route( "**/wp-admin/post.php", ( route ) => route.abort( "aborted" ) );
	await page.locator( "#publish" ).click();
	await page.waitForTimeout( 500 );
	await source( page ).press( "End" );
	await source( page ).pressSequentially( " more" );
	await source( page ).press( "ControlOrMeta+s" );
	await expect( saveState( page ) ).toHaveText( "Saved" );
	expect( ( await stored( page, id ) ).content.raw ).toBe( '$TX,"Live"$ more' );
} );

test( "a draft written before its title has no title", async ( { page } ) => {
	const id = await newPost( page, "", '$TX,"Body first"$' );
	await expect( saveState( page ) ).toHaveText( "Autosaved", { timeout: 15000 } );
	await openEditor( page, id );
	await expect( page.locator( "#title" ) ).toHaveValue( "" );
} );

test( "previewing a draft is not mistaken for someone else's change", async ( { page, context } ) => {
	const id = await newPost( page, "DolPress preview", '$TX,"One"$\n$TX,"Two"$' );
	await expect( saveState( page ) ).toHaveText( "Autosaved", { timeout: 15000 } );
	await page.waitForTimeout( 1100 );
	const [ preview ] = await Promise.all( [ context.waitForEvent( "page" ), page.locator( "#post-preview" ).click() ] );
	await expect( preview.locator( ".dolpress-document" ) ).toContainText( "Two" );
	await preview.close();
	await source( page ).press( "ControlOrMeta+End" );
	await source( page ).pressSequentially( " three" );
	await source( page ).press( "ControlOrMeta+s" );
	await expect( saveState( page ) ).toHaveText( "Saved" );
	expect( ( await stored( page, id ) ).content.raw ).toContain( "three" );
} );

/** Runs steps as an author, who may not write HTML, in a draft of their own. */
async function asAuthor( browser: Browser, admin: Page, steps: ( page: Page, id: number ) => Promise<void> ): Promise<void> {
	const username = `dolpress-${Date.now()}`;
	const password = `${Math.random()}-${username}`;
	await openEditor( admin, postId );
	const user = await fromOpenEditor<{ id: number }>( admin, { path: "/wp/v2/users", method: "POST", data: { username, password, email: `${username}@example.org`, roles: [ "author" ] } } );
	const context = await browser.newContext();
	try {
		const page = await context.newPage();
		await logIn( page, username, password );
		await steps( page, await newPost( page, "DolPress author", '$TX,"Start"$' ) );
	} finally {
		await context.close();
		await openEditor( admin, postId );
		// Their posts go with them.
		await fromOpenEditor( admin, { path: `/wp/v2/users/${user.id}?force=true&reassign=false`, method: "DELETE" } );
	}
}

test( "what an author types is saved whole", async ( { browser, page } ) => {
	await asAuthor( browser, page, async ( author, id ) => {
		await source( author ).fill( 'if a<b then $TX,"x < y & z"$ and a<b, c>d; see <https://example.org> $TX,"end"$' );
		await source( author ).press( "ControlOrMeta+s" );
		await expect( saveState( author ) ).toHaveText( "Saved" );
		await openEditor( author, id, "rendered" );
		await expect( author.locator( ".dp-rendered" ) ).toHaveText( "if a<b then x < y & z and a<b, c>d; see <https://example.org> end" );
	} );
} );

test( "an author's own preview is not mistaken for someone else's change", async ( { browser, page } ) => {
	await asAuthor( browser, page, async ( author, id ) => {
		await expect( saveState( author ) ).toHaveText( "Autosaved", { timeout: 15000 } );
		for ( const html of [ "", '$HC,"<i>Q & A</i>"$' ] ) {
			await openEditor( author, id );
			await source( author ).fill( `${html}$TX,"Start"$` );
			await source( author ).press( "ControlOrMeta+s" );
			await expect( saveState( author ) ).toHaveText( "Saved" );
			await openEditor( author, id );
			await author.waitForTimeout( 1100 );
			await source( author ).fill( `${html}$TX,"Tom & Jerry"$ a<b` );
			const [ preview ] = await Promise.all( [ author.context().waitForEvent( "page" ), author.locator( "#post-preview" ).click() ] );
			await expect( preview.locator( ".dolpress-document" ) ).toContainText( "Tom & Jerry a<b" );
			await preview.close();
			await source( author ).press( "ControlOrMeta+End" );
			await source( author ).pressSequentially( " more" );
			await source( author ).press( "ControlOrMeta+s" );
			await expect( saveState( author ) ).toHaveText( "Saved" );
		}

		// In HTML an encoded tag is something else: this is a change.
		await author.waitForTimeout( 1100 );
		await fromOpenEditor( page, { path: `/wp/v2/posts/${id}`, method: "POST", data: { content: '$HC,"&lt;i&gt;Q &amp; A&lt;/i&gt;"$$TX,"Tom &amp; Jerry"$ a&lt;b more' } } );
		await source( author ).press( "ControlOrMeta+s" );
		await expect( saveState( author ) ).toHaveText( "Save blocked: changed elsewhere" );
	} );
} );

test( "work typed without a connection is saved once it is back", async ( { context, page } ) => {
	const id = await newPost( page, "DolPress offline", '$TX,"Before"$' );
	await expect( saveState( page ) ).toHaveText( "Autosaved", { timeout: 15000 } );
	await context.setOffline( true );
	await source( page ).fill( '$TX,"Typed offline"$' );
	await expect( saveState( page ) ).toContainText( "Save failed", { timeout: 15000 } );
	await context.setOffline( false );
	await expect( saveState( page ) ).toHaveText( "Autosaved", { timeout: 40000 } );
	expect( ( await stored( page, id ) ).content.raw ).toBe( '$TX,"Typed offline"$' );
} );

test( "a sprite added after signing in again is saved with its picture", async ( { context, page } ) => {
	const id = await newPost( page, "DolPress session", '$TX,"Before"$' );
	await expect( saveState( page ) ).toHaveText( "Autosaved", { timeout: 15000 } );
	const signIn = page.locator( "#wp-auth-check" );
	// WordPress looks once a minute; ask it to look now.
	const untilItIs = ( state: "visible" | "hidden" ) =>
		expect( async () => {
			await page.evaluate( () => ( window as unknown as { wp: { heartbeat: { connectNow: () => void } } } ).wp.heartbeat.connectNow() );
			await signIn.waitFor( { state, timeout: 5000 } );
		} ).toPass( { timeout: 60000 } );
	await context.clearCookies();
	await untilItIs( "visible" );
	const other = await context.newPage();
	await logIn( other );
	await other.close();
	await untilItIs( "hidden" );
	await page.locator( "[data-action=insert-sprite]" ).click();
	await page.locator( "#save-post" ).click();
	// Not the address: WordPress removes "message" from it as soon as the page loads.
	await page.locator( "#message" ).waitFor();
	const { bins } = await fromOpenEditor<{ bins: unknown[] }>( page, { path: `/dolpress/v1/bins?postId=${id}` } );
	expect( bins ).toHaveLength( 1 );
} );

test( "a post can be converted, previewed and restored", async ( { page, context } ) => {
	const id = await publish( page, "" );
	await openEditor( page, id );
	const original = "Use the <b>bold</b> tag.\n\nSecond paragraph.";
	await fromOpenEditor( page, { path: `/wp/v2/posts/${id}`, method: "POST", data: { content: original } } );
	const native = page.locator( "p", { hasText: /^Second paragraph\.$/ } );
	await page.goto( `${base}/?p=${id}` );
	await expect( native ).toHaveCount( 1 );

	// The preview shows what publishing will do.
	await page.goto( `${base}/wp-admin/post.php?post=${id}&action=edit&dolpress_open=1` );
	await page.locator( "#dp-tab-source" ).click();
	await source( page ).press( "ControlOrMeta+End" );
	await source( page ).pressSequentially( " More." );
	const [ preview ] = await Promise.all( [ context.waitForEvent( "page" ), page.locator( "#post-preview" ).click() ] );
	await expect( preview.locator( ".dolpress-document" ) ).toContainText( "Use the <b>bold</b> tag." );
	await preview.close();
	await page.goto( `${base}/?p=${id}` );
	await expect( native ).toHaveCount( 1 );

	await page.goto( `${base}/wp-admin/post.php?post=${id}&action=edit&dolpress_open=1` );
	await page.locator( "#dp-tab-source" ).click();
	await source( page ).press( "ControlOrMeta+End" );
	await source( page ).pressSequentially( " More." );
	await page.locator( "#publish" ).click();
	await page.locator( "#message", { hasText: "updated" } ).waitFor();
	await page.goto( `${base}/?p=${id}` );
	await expect( page.locator( ".dolpress-document" ) ).toContainText( "Use the <b>bold</b> tag." );

	// Restoring the version from before gives the ordinary post back.
	await openEditor( page, id );
	const revisions = await fromOpenEditor<Array<{ id: number; content: { raw: string } }>>( page, { path: `/wp/v2/posts/${id}/revisions?context=edit` } );
	// In a tab of its own: afterwards the block editor sends itself to other addresses while it starts.
	const history = await context.newPage();
	await history.goto( `${base}/wp-admin/revision.php?revision=${revisions.find( ( { content } ) => content.raw === original )?.id}` );
	await history.locator( ".restore-revision" ).first().click();
	await history.waitForURL( /post\.php/ );
	await history.close();
	await page.goto( `${base}/?p=${id}` );
	await expect( native ).toHaveCount( 1 );
} );

test( "the autosave of a published post is complete enough to restore", async ( { page } ) => {
	const id = await publish( page, '$TX,"Live"$' );
	await openEditor( page, id );
	await fromOpenEditor( page, { path: `/wp/v2/posts/${id}`, method: "POST", data: { excerpt: "Kept summary" } } );
	await openEditor( page, id );
	await source( page ).press( "End" );
	await source( page ).pressSequentially( " more" );
	await expect( saveState( page ) ).toHaveText( "Autosaved", { timeout: 15000 } );
	const [ autosave ] = await fromOpenEditor<Array<{ title: { raw: string }; excerpt: { raw: string } }>>( page, {
		path: `/wp/v2/posts/${id}/autosaves?context=edit`,
	} );
	expect( [ autosave.title.raw, autosave.excerpt.raw ] ).toEqual( [ "DolPress e2e", "Kept summary" ] );
} );
