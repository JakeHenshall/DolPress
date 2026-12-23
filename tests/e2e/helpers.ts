import { expect, type Page } from "@playwright/test";

export const base = process.env.PLAYWRIGHT_BASE_URL;
export const postId = Number( process.env.DOLPRESS_POST_ID );
export const skipReason = "Set PLAYWRIGHT_BASE_URL and DOLPRESS_POST_ID to run WordPress end-to-end tests.";

export async function logIn( page: Page, name = process.env.WP_ADMIN_USER || "admin", password = process.env.WP_ADMIN_PASSWORD || "password" ): Promise<void> {
	await page.goto( `${base}/wp-login.php` );
	// WordPress moves focus here shortly after load; typing before it does can
	// put the password in this box.
	const user = page.locator( "#user_login" );
	await expect( user ).toBeFocused();
	await user.fill( name );
	await page.locator( "#user_pass" ).fill( password );
	await Promise.all( [ page.waitForURL( /wp-admin/ ), page.locator( "#wp-submit" ).click() ] );
}

/** The editor reopens in the view used last, so tests always choose one. */
export async function openEditor( page: Page, id: number, view: "source" | "rendered" | "split" = "source" ): Promise<void> {
	await page.goto( `${base}/wp-admin/post.php?post=${id}&action=edit` );
	await page.locator( `#dp-tab-${view}` ).click();
	await expect( page.locator( ".dp-shell" ) ).toHaveAttribute( "data-mode", view );
}

/** Calls the REST API from the editor that is open, as another person would. */
export async function fromOpenEditor<T>( page: Page, args: Record<string, unknown> ): Promise<T> {
	// A page that has just been submitted shows its message before its scripts run.
	await page.waitForFunction( () => typeof ( window as { wp?: { apiFetch?: unknown } } ).wp?.apiFetch === "function" );
	return page.evaluate(
		( request ) => ( window as unknown as { wp: { apiFetch: ( r: unknown ) => Promise<unknown> } } ).wp.apiFetch( request ) as Promise<never>,
		args
	);
}

async function rest<T>( page: Page, args: Record<string, unknown> ): Promise<T> {
	await openEditor( page, postId );
	return fromOpenEditor<T>( page, args );
}

const created: number[] = [];

export function deleteLater( id: number ): number {
	created.push( id );
	return id;
}

/** Creates a published post and returns its id. Dated back so it never pushes other posts off the blog page. */
export async function publish( page: Page, content: string ): Promise<number> {
	const data = { title: "DolPress e2e", status: "publish", date: "2001-01-01T00:00:00", content };
	const { id } = await rest<{ id: number }>( page, { path: "/wp/v2/posts", method: "POST", data } );
	return deleteLater( id );
}

export async function deletePublished( page: Page ): Promise<void> {
	for ( const id of created.splice( 0 ) ) {
		await rest( page, { path: `/wp/v2/posts/${id}?force=true`, method: "DELETE" } );
	}
}
