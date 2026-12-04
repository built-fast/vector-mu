<?php

declare(strict_types=1);

namespace VectorMU\Login;

/**
 * A verified login token's payload.
 */
final class LoginClaims {

	/**
	 * @param string $kid   The signing key's ID.
	 * @param string $host  The hostname the token logs in to.
	 * @param string $login The WordPress user_login it logs in as.
	 * @param string $sub   The control panel user's ID.
	 * @param string $jti   The token's own ID, recorded so it logs in once.
	 * @param int    $iat   Issued at, Unix seconds.
	 * @param int    $exp   Expires at, Unix seconds.
	 */
	public function __construct(
		public readonly string $kid,
		public readonly string $host,
		public readonly string $login,
		public readonly string $sub,
		public readonly string $jti,
		public readonly int $iat,
		public readonly int $exp
	) {
	}
}
