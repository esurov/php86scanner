<?php

declare(strict_types=1);

/**
 * Curated catalog of Rector rules that address code which BREAKS (removed /
 * fatal / changed behaviour) or is DEPRECATED on PHP 8.6.
 *
 * Deliberately NOT included: anything that merely modernizes code
 * (str_contains, match, promoted properties, readonly, arrow functions,
 * clamp(), first-class callables, #[Override], array_first(), ...).
 *
 * RemoveExtraParametersRector is not used either: it only touches calls to
 * user-defined functions (extra arguments there are legal in every version).
 *
 * Also not included: rules whose rewrite is not semantically equivalent
 * (e.g. jpeg2wbmp -> imagecreatefromjpeg, gmp_random -> gmp_random_bits) or
 * that reorder signatures and call sites (OptionalParametersAfterRequired).
 * Those are still REPORTED by PHPCompatibility, but must be fixed by hand.
 *
 * Fields:
 *   rule        Rector rule class
 *   config      configuration for configurable rules (null = plain rule)
 *   since       PHP version where the construct got deprecated/removed
 *   severity    'error'      - fatal / removed / silently changed behaviour on 8.6
 *               'deprecated' - still works on 8.6 but emits E_DEPRECATED
 *   requires    minimum PHP version on which the REWRITTEN code still runs.
 *               If the project's current version (--from) is lower, the rule
 *               is reported but not applied by `fix`.
 *   opt_in      only used when explicitly enabled (noisy / heuristic rules)
 *   silent      the construct still runs but silently changed meaning in `since`.
 *               If the project already runs on >= since (--from), the code
 *               already has the new behaviour, so the rule is skipped.
 *   note        short human explanation
 */

use PhpParser\Node\Expr\Cast\Bool_;
use PhpParser\Node\Expr\Cast\Double;
use PhpParser\Node\Expr\Cast\Int_;
use PhpParser\Node\Expr\Cast\String_;
use Rector\Removing\ValueObject\RemoveFuncCallArg;
use Rector\Renaming\ValueObject\MethodCallRename;
use Rector\Renaming\ValueObject\RenameCast;
use Rector\Renaming\ValueObject\RenameClassAndConstFetch;

$pdoConstants = [];
foreach ([
    'Dblib' => ['DBLIB_ATTR_CONNECTION_TIMEOUT', 'DBLIB_ATTR_QUERY_TIMEOUT', 'DBLIB_ATTR_STRINGIFY_UNIQUEIDENTIFIER', 'DBLIB_ATTR_VERSION', 'DBLIB_ATTR_TDS_VERSION', 'DBLIB_ATTR_SKIP_EMPTY_ROWSETS', 'DBLIB_ATTR_DATETIME_CONVERT'],
    'Firebird' => ['FB_ATTR_DATE_FORMAT', 'FB_ATTR_TIME_FORMAT', 'FB_ATTR_TIMESTAMP_FORMAT'],
    'Mysql' => ['MYSQL_ATTR_USE_BUFFERED_QUERY', 'MYSQL_ATTR_LOCAL_INFILE', 'MYSQL_ATTR_LOCAL_INFILE_DIRECTORY', 'MYSQL_ATTR_INIT_COMMAND', 'MYSQL_ATTR_MAX_BUFFER_SIZE', 'MYSQL_ATTR_READ_DEFAULT_FILE', 'MYSQL_ATTR_READ_DEFAULT_GROUP', 'MYSQL_ATTR_COMPRESS', 'MYSQL_ATTR_DIRECT_QUERY', 'MYSQL_ATTR_FOUND_ROWS', 'MYSQL_ATTR_IGNORE_SPACE', 'MYSQL_ATTR_SSL_KEY', 'MYSQL_ATTR_SSL_CERT', 'MYSQL_ATTR_SSL_CA', 'MYSQL_ATTR_SSL_CAPATH', 'MYSQL_ATTR_SSL_CIPHER', 'MYSQL_ATTR_SSL_VERIFY_SERVER_CERT', 'MYSQL_ATTR_SERVER_PUBLIC_KEY', 'MYSQL_ATTR_MULTI_STATEMENTS'],
    'Odbc' => ['ODBC_ATTR_USE_CURSOR_LIBRARY', 'ODBC_ATTR_ASSUME_UTF8', 'ODBC_SQL_USE_IF_NEEDED', 'ODBC_SQL_USE_DRIVER', 'ODBC_SQL_USE_ODBC'],
    'Pgsql' => ['PGSQL_ATTR_DISABLE_PREPARES'],
    'Sqlite' => ['SQLITE_ATTR_EXTENDED_RESULT_CODES', 'SQLITE_ATTR_OPEN_FLAGS' => 'OPEN_FLAGS', 'SQLITE_ATTR_READONLY_STATEMENT', 'SQLITE_DETERMINISTIC', 'SQLITE_OPEN_READONLY', 'SQLITE_OPEN_READWRITE', 'SQLITE_OPEN_CREATE'],
] as $driver => $constants) {
    foreach ($constants as $old => $new) {
        if (is_int($old)) {
            $old = $new;
            $new = preg_replace('/^[A-Z]+_/', '', $old);
        }
        $pdoConstants[] = new RenameClassAndConstFetch('PDO', $old, 'Pdo\\' . $driver, $new);
    }
}

return [
    // ---------------------------------------------------------------- 7.0
    ['rule' => Rector\Php70\Rector\ClassMethod\Php4ConstructorRector::class, 'since' => '8.0', 'silent' => true, 'severity' => 'error', 'note' => 'PHP 4 style constructors are plain methods since PHP 8.0'],
    ['rule' => Rector\Php70\Rector\FuncCall\EregToPregMatchRector::class, 'since' => '7.0', 'severity' => 'error', 'note' => 'ereg*() functions were removed'],
    ['rule' => Rector\Php70\Rector\FuncCall\CallUserMethodRector::class, 'since' => '7.0', 'severity' => 'error', 'note' => 'call_user_method*() was removed'],
    ['rule' => Rector\Php70\Rector\List_\EmptyListRector::class, 'since' => '7.0', 'severity' => 'error', 'note' => 'empty list() is a fatal error'],
    ['rule' => Rector\Php70\Rector\Break_\BreakNotInLoopOrSwitchToReturnRector::class, 'since' => '7.0', 'severity' => 'error', 'note' => 'break outside loop/switch is a fatal error'],
    ['rule' => Rector\Php70\Rector\Switch_\ReduceMultipleDefaultSwitchRector::class, 'since' => '7.0', 'severity' => 'error', 'note' => 'multiple default: in switch is a fatal error'],
    ['rule' => Rector\Php70\Rector\FuncCall\RenameMktimeWithoutArgsToTimeRector::class, 'since' => '8.0', 'severity' => 'error', 'note' => 'mktime() without arguments throws ArgumentCountError'],
    ['rule' => Rector\Php70\Rector\FunctionLike\ExceptionHandlerTypehintRector::class, 'since' => '7.0', 'severity' => 'error', 'note' => 'exception handlers receive Throwable, an Exception type hint causes a TypeError'],
    ['rule' => Rector\Php70\Rector\Assign\ListSplitStringRector::class, 'since' => '7.0', 'silent' => true, 'severity' => 'error', 'note' => 'list() no longer unpacks strings'],
    ['rule' => Rector\Php70\Rector\Variable\WrapVariableVariableNameInCurlyBracesRector::class, 'since' => '7.0', 'silent' => true, 'severity' => 'error', 'note' => 'uniform variable syntax changed evaluation order'],

    // ---------------------------------------------------------------- 7.1
    ['rule' => Rector\Php71\Rector\Assign\AssignArrayToStringRector::class, 'since' => '7.1', 'severity' => 'error', 'note' => '[] on an empty string is a fatal error'],
    ['rule' => Rector\Php71\Rector\BinaryOp\BinaryOpBetweenNumberAndStringRector::class, 'since' => '8.0', 'severity' => 'error', 'note' => 'arithmetic with non-numeric strings throws TypeError'],

    // ---------------------------------------------------------------- 7.2
    ['rule' => Rector\Php72\Rector\FuncCall\CreateFunctionToAnonymousFunctionRector::class, 'since' => '8.0', 'severity' => 'error', 'note' => 'create_function() was removed'],
    ['rule' => Rector\Php72\Rector\Assign\ListEachRector::class, 'since' => '8.0', 'severity' => 'error', 'note' => 'each() was removed'],
    ['rule' => Rector\Php72\Rector\While_\WhileEachToForeachRector::class, 'since' => '8.0', 'severity' => 'error', 'note' => 'each() was removed'],
    ['rule' => Rector\Php72\Rector\Assign\ReplaceEachAssignmentWithKeyCurrentRector::class, 'since' => '8.0', 'severity' => 'error', 'note' => 'each() was removed'],
    ['rule' => Rector\Php72\Rector\FuncCall\ParseStrWithResultArgumentRector::class, 'since' => '8.0', 'severity' => 'error', 'note' => 'parse_str() requires the result argument'],
    ['rule' => Rector\Php72\Rector\FuncCall\StringifyDefineRector::class, 'since' => '8.0', 'severity' => 'error', 'note' => 'define() requires a string name'],
    ['rule' => Rector\Php72\Rector\FuncCall\StringsAssertNakedRector::class, 'since' => '8.0', 'severity' => 'error', 'note' => 'assert() with a string argument is no longer evaluated'],
    ['rule' => Rector\Php72\Rector\Unset_\UnsetCastRector::class, 'since' => '8.0', 'severity' => 'error', 'note' => '(unset) cast was removed'],
    ['rule' => Rector\Php72\Rector\FuncCall\GetClassOnNullRector::class, 'since' => '8.0', 'severity' => 'error', 'note' => 'get_class(null) throws TypeError'],
    ['rule' => Rector\Renaming\Rector\FuncCall\RenameFunctionRector::class, 'config' => ['read_exif_data' => 'exif_read_data'], 'since' => '8.0', 'severity' => 'error', 'note' => 'removed function alias'],

    // ---------------------------------------------------------------- 7.3
    ['rule' => Rector\Php73\Rector\FuncCall\SensitiveDefineRector::class, 'since' => '8.0', 'severity' => 'error', 'note' => 'case-insensitive constants were removed'],
    ['rule' => Rector\Php73\Rector\ConstFetch\SensitiveConstantNameRector::class, 'since' => '8.0', 'severity' => 'error', 'fix' => false, 'note' => 'constant used in the wrong case or bare word used as string (e.g. $a[key]): Error since 8.0 - Rector\'s rewrite is often wrong, fix manually'],
    ['rule' => Rector\Php73\Rector\String_\SensitiveHereNowDocRector::class, 'since' => '7.3', 'severity' => 'error', 'note' => 'heredoc closing marker inside the body ends the string early'],
    ['rule' => Rector\Php73\Rector\FuncCall\RegexDashEscapeRector::class, 'since' => '7.3', 'severity' => 'error', 'note' => 'PCRE2 rejects unescaped dash in character class'],
    ['rule' => Rector\Php73\Rector\FuncCall\StringifyStrNeedlesRector::class, 'since' => '8.0', 'silent' => true, 'severity' => 'changed', 'fix' => false, 'note' => 'needle of unknown type: if it is an int, PHP 8 searches for the digits instead of chr(int) - review'],
    ['rule' => Rector\Renaming\Rector\FuncCall\RenameFunctionRector::class, 'config' => [
        'image2wbmp' => 'imagewbmp', 'mbregex_encoding' => 'mb_regex_encoding', 'mbereg' => 'mb_ereg', 'mberegi' => 'mb_eregi',
        'mbereg_replace' => 'mb_ereg_replace', 'mberegi_replace' => 'mb_eregi_replace', 'mbsplit' => 'mb_split',
        'mbereg_match' => 'mb_ereg_match', 'mbereg_search' => 'mb_ereg_search', 'mbereg_search_pos' => 'mb_ereg_search_pos',
        'mbereg_search_regs' => 'mb_ereg_search_regs', 'mbereg_search_init' => 'mb_ereg_search_init',
        'mbereg_search_getregs' => 'mb_ereg_search_getregs', 'mbereg_search_getpos' => 'mb_ereg_search_getpos',
    ], 'since' => '8.0', 'severity' => 'error', 'note' => 'removed function alias'],

    // ---------------------------------------------------------------- 7.4
    ['rule' => Rector\Php74\Rector\FuncCall\ArrayKeyExistsOnPropertyRector::class, 'since' => '8.0', 'severity' => 'error', 'note' => 'array_key_exists() on objects was removed'],
    ['rule' => Rector\Php74\Rector\FuncCall\FilterVarToAddSlashesRector::class, 'since' => '8.0', 'severity' => 'error', 'note' => 'FILTER_SANITIZE_MAGIC_QUOTES was removed'],
    ['rule' => Rector\Php74\Rector\StaticCall\ExportToReflectionFunctionRector::class, 'since' => '8.0', 'severity' => 'error', 'note' => 'Reflection*::export() was removed'],
    ['rule' => Rector\Php74\Rector\FuncCall\MbStrrposEncodingArgumentPositionRector::class, 'since' => '8.0', 'severity' => 'error', 'note' => 'encoding as 3rd argument of mb_strrpos() was removed'],
    ['rule' => Rector\Php74\Rector\ArrayDimFetch\CurlyToSquareBracketArrayStringRector::class, 'since' => '8.0', 'severity' => 'error', 'note' => 'curly brace offset access is a fatal error'],
    ['rule' => Rector\Php74\Rector\FuncCall\MoneyFormatToNumberFormatRector::class, 'since' => '8.0', 'severity' => 'error', 'fix' => false, 'note' => 'money_format() was removed (number_format() is not locale-aware)'],
    ['rule' => Rector\Php74\Rector\Ternary\ParenthesizeNestedTernaryRector::class, 'since' => '8.0', 'severity' => 'error', 'note' => 'unparenthesized nested ternary is a fatal error'],
    ['rule' => Rector\Php74\Rector\FuncCall\RestoreIncludePathToIniRestoreRector::class, 'since' => '8.0', 'severity' => 'error', 'note' => 'restore_include_path() was removed'],
    ['rule' => Rector\Php74\Rector\FuncCall\HebrevcToNl2brHebrevRector::class, 'since' => '8.0', 'severity' => 'error', 'note' => 'hebrevc() was removed'],
    ['rule' => Rector\Php74\Rector\FuncCall\ConsistentImplodeRector::class, 'since' => '8.0', 'severity' => 'error', 'note' => 'implode() with reversed arguments was removed'],
    ['rule' => Rector\Renaming\Rector\Cast\RenameCastRector::class, 'config' => [new RenameCast(Double::class, Double::KIND_REAL, Double::KIND_FLOAT)], 'since' => '8.0', 'severity' => 'error', 'note' => '(real) cast was removed'],
    ['rule' => Rector\Renaming\Rector\FuncCall\RenameFunctionRector::class, 'config' => ['is_real' => 'is_float'], 'since' => '8.0', 'severity' => 'error', 'note' => 'removed function alias'],

    // ---------------------------------------------------------------- 8.0
    ['rule' => Rector\DeadCode\Rector\StaticCall\RemoveParentCallWithoutParentRector::class, 'since' => '8.0', 'severity' => 'error', 'fix' => false, 'note' => 'parent:: method does not exist (usually the parent only has a PHP 4 constructor: fixed by renaming that one, never by deleting this call)'],
    ['rule' => Rector\Php80\Rector\ClassMethod\SetStateToStaticRector::class, 'since' => '8.0', 'severity' => 'error', 'note' => '__set_state() must be static'],
    ['rule' => Rector\Php80\Rector\ClassMethod\FinalPrivateToPrivateVisibilityRector::class, 'since' => '8.0', 'severity' => 'deprecated', 'note' => 'private methods cannot be final (compile warning)'],
    ['rule' => Rector\Php80\Rector\ClassMethod\AddParamBasedOnParentClassMethodRector::class, 'since' => '8.0', 'severity' => 'error', 'note' => 'incompatible method signature is a fatal error'],
    ['rule' => Rector\Php80\Rector\FuncCall\GetHeadersArgumentFormatRector::class, 'since' => '8.0', 'severity' => 'error', 'note' => 'get_headers() format argument must be bool'],
    ['rule' => Rector\Php80\Rector\FuncCall\VersionCompareFuncCallArgumentRector::class, 'since' => '8.0', 'severity' => 'error', 'note' => 'invalid version_compare() operator throws ValueError'],
    ['rule' => Rector\Renaming\Rector\FuncCall\RenameFunctionRector::class, 'config' => [
        'pg_clientencoding' => 'pg_client_encoding', 'pg_cmdtuples' => 'pg_affected_rows', 'pg_errormessage' => 'pg_last_error',
        'pg_fieldisnull' => 'pg_field_is_null', 'pg_fieldname' => 'pg_field_name', 'pg_fieldnum' => 'pg_field_num',
        'pg_fieldprtlen' => 'pg_field_prtlen', 'pg_fieldsize' => 'pg_field_size', 'pg_fieldtype' => 'pg_field_type',
        'pg_freeresult' => 'pg_free_result', 'pg_getlastoid' => 'pg_last_oid', 'pg_loclose' => 'pg_lo_close',
        'pg_locreate' => 'pg_lo_create', 'pg_loexport' => 'pg_lo_export', 'pg_loimport' => 'pg_lo_import',
        'pg_loopen' => 'pg_lo_open', 'pg_loread' => 'pg_lo_read', 'pg_loreadall' => 'pg_lo_read_all',
        'pg_lounlink' => 'pg_lo_unlink', 'pg_lowrite' => 'pg_lo_write', 'pg_numfields' => 'pg_num_fields',
        'pg_numrows' => 'pg_num_rows', 'pg_result' => 'pg_fetch_result', 'pg_setclientencoding' => 'pg_set_client_encoding',
    ], 'since' => '8.0', 'severity' => 'deprecated', 'note' => 'deprecated pgsql function alias'],

    // ---------------------------------------------------------------- 8.1
    ['rule' => Rector\Php81\Rector\FuncCall\NullToStrictIntPregSlitFuncCallLimitArgRector::class, 'since' => '8.1', 'severity' => 'deprecated', 'note' => 'null passed to non-nullable int parameter'],
    ['rule' => Rector\Php81\Rector\FuncCall\NullToStrictStringFuncCallArgRector::class, 'since' => '8.1', 'severity' => 'deprecated', 'opt_in' => true, 'note' => 'null passed to non-nullable string parameter of internal function'],
    ['rule' => Rector\Php81\Rector\MethodCall\RemoveReflectionSetAccessibleCallsRector::class, 'since' => '8.5', 'severity' => 'deprecated', 'requires' => '8.1', 'note' => 'Reflection*::setAccessible() is a deprecated no-op'],

    // ---------------------------------------------------------------- 8.2
    ['rule' => Rector\Php82\Rector\FuncCall\Utf8DecodeEncodeToMbConvertEncodingRector::class, 'since' => '8.2', 'severity' => 'deprecated', 'note' => 'utf8_encode()/utf8_decode() are deprecated (fix needs ext-mbstring)'],
    ['rule' => Rector\Php82\Rector\Encapsed\VariableInStringInterpolationFixerRector::class, 'since' => '8.2', 'severity' => 'deprecated', 'note' => '"${var}" string interpolation is deprecated'],

    // ---------------------------------------------------------------- 8.3
    ['rule' => Rector\Php83\Rector\FuncCall\CombineHostPortLdapUriRector::class, 'since' => '8.3', 'severity' => 'deprecated', 'note' => 'ldap_connect() with host and port is deprecated'],
    ['rule' => Rector\Php83\Rector\FuncCall\RemoveGetClassGetParentClassNoArgsRector::class, 'since' => '8.3', 'severity' => 'deprecated', 'note' => 'get_class()/get_parent_class() without arguments are deprecated'],

    // ---------------------------------------------------------------- 8.4
    ['rule' => Rector\Php84\Rector\Param\ExplicitNullableParamTypeRector::class, 'since' => '8.4', 'severity' => 'deprecated', 'note' => 'implicitly nullable parameter type is deprecated'],
    ['rule' => Rector\Php84\Rector\FuncCall\AddEscapeArgumentRector::class, 'since' => '8.4', 'severity' => 'deprecated', 'note' => 'CSV functions need an explicit $escape argument'],

    // ---------------------------------------------------------------- 8.5
    ['rule' => Rector\Php85\Rector\ClassMethod\NullDebugInfoReturnRector::class, 'since' => '8.5', 'severity' => 'deprecated', 'note' => 'returning null from __debugInfo() is deprecated'],
    ['rule' => Rector\Php85\Rector\FuncCall\ArrayKeyExistsNullToEmptyStringRector::class, 'since' => '8.5', 'severity' => 'deprecated', 'note' => 'null as array offset is deprecated'],
    ['rule' => Rector\Php85\Rector\FuncCall\ChrArgModuloRector::class, 'since' => '8.5', 'severity' => 'deprecated', 'note' => 'chr() with value outside 0-255 is deprecated'],
    ['rule' => Rector\Php85\Rector\FuncCall\OrdSingleByteRector::class, 'since' => '8.5', 'severity' => 'deprecated', 'note' => 'ord() with a non single-byte string is deprecated'],
    ['rule' => Rector\Php85\Rector\FuncCall\RemoveFinfoBufferContextArgRector::class, 'since' => '8.5', 'severity' => 'deprecated', 'note' => 'finfo_buffer() $context argument is deprecated'],
    ['rule' => Rector\Php85\Rector\ShellExec\ShellExecFunctionCallOverBackticksRector::class, 'since' => '8.5', 'severity' => 'deprecated', 'note' => 'backtick operator is deprecated'],
    ['rule' => Rector\Php85\Rector\Switch_\ColonAfterSwitchCaseRector::class, 'since' => '8.5', 'severity' => 'deprecated', 'note' => 'semicolon after case is deprecated'],
    ['rule' => Rector\Removing\Rector\FuncCall\RemoveFuncCallArgRector::class, 'config' => [
        new RemoveFuncCallArg('openssl_pkey_derive', 2),
        new RemoveFuncCallArg('get_defined_functions', 0),
    ], 'since' => '8.5', 'severity' => 'deprecated', 'note' => 'deprecated function argument'],
    ['rule' => Rector\Renaming\Rector\MethodCall\RenameMethodRector::class, 'config' => [
        new MethodCallRename('SplObjectStorage', 'contains', 'offsetExists'),
        new MethodCallRename('SplObjectStorage', 'attach', 'offsetSet'),
        new MethodCallRename('SplObjectStorage', 'detach', 'offsetUnset'),
    ], 'since' => '8.5', 'severity' => 'deprecated', 'note' => 'deprecated SplObjectStorage method'],
    ['rule' => Rector\Renaming\Rector\MethodCall\RenameMethodRector::class, 'config' => [
        new MethodCallRename('PDO', 'pgsqlCopyFromArray', 'copyFromArray'),
        new MethodCallRename('PDO', 'pgsqlCopyFromFile', 'copyFromFile'),
        new MethodCallRename('PDO', 'pgsqlCopyToArray', 'copyToArray'),
        new MethodCallRename('PDO', 'pgsqlCopyToFile', 'copyToFile'),
        new MethodCallRename('PDO', 'pgsqlGetNotify', 'getNotify'),
        new MethodCallRename('PDO', 'pgsqlGetPid', 'getPid'),
        new MethodCallRename('PDO', 'pgsqlLOBCreate', 'lobCreate'),
        new MethodCallRename('PDO', 'pgsqlLOBOpen', 'lobOpen'),
        new MethodCallRename('PDO', 'pgsqlLOBUnlink', 'lobUnlink'),
        new MethodCallRename('PDO', 'sqliteCreateAggregate', 'createAggregate'),
        new MethodCallRename('PDO', 'sqliteCreateCollation', 'createCollation'),
        new MethodCallRename('PDO', 'sqliteCreateFunction', 'createFunction'),
    ], 'since' => '8.5', 'severity' => 'deprecated', 'requires' => '8.4', 'note' => 'driver specific PDO methods are deprecated (fix needs Pdo\\* subclasses)'],
    ['rule' => Rector\Renaming\Rector\ClassConstFetch\RenameClassConstFetchRector::class, 'config' => $pdoConstants, 'since' => '8.5', 'severity' => 'deprecated', 'requires' => '8.4', 'note' => 'driver specific PDO constants are deprecated (fix needs Pdo\\* subclasses)'],
    ['rule' => Rector\Renaming\Rector\FuncCall\RenameFunctionRector::class, 'config' => [
        'socket_set_timeout' => 'stream_set_timeout',
        'mysqli_execute' => 'mysqli_stmt_execute',
    ], 'since' => '8.5', 'severity' => 'deprecated', 'note' => 'deprecated function alias'],
    ['rule' => Rector\Renaming\Rector\Cast\RenameCastRector::class, 'config' => [
        new RenameCast(Int_::class, Int_::KIND_INTEGER, Int_::KIND_INT),
        new RenameCast(Bool_::class, Bool_::KIND_BOOLEAN, Bool_::KIND_BOOL),
        new RenameCast(Double::class, Double::KIND_DOUBLE, Double::KIND_FLOAT),
        new RenameCast(String_::class, String_::KIND_BINARY, String_::KIND_STRING),
    ], 'since' => '8.5', 'severity' => 'deprecated', 'note' => 'non-canonical cast names are deprecated'],
    ['rule' => Rector\Removing\Rector\FuncCall\RemoveFuncCallRector::class, 'config' => ['curl_close', 'curl_share_close', 'finfo_close', 'imagedestroy', 'xml_parser_free'], 'since' => '8.5', 'severity' => 'deprecated', 'requires' => '8.0', 'note' => 'no-op resource close function is deprecated'],
    ['rule' => Rector\Renaming\Rector\ConstFetch\RenameConstantRector::class, 'config' => ['FILTER_DEFAULT' => 'FILTER_UNSAFE_RAW'], 'since' => '8.5', 'severity' => 'deprecated', 'note' => 'FILTER_DEFAULT is deprecated'],

    // ---------------------------------------------------------------- 8.6
    ['rule' => Rector\Renaming\Rector\FuncCall\RenameFunctionRector::class, 'config' => [
        'is_integer' => 'is_int', 'is_long' => 'is_int', 'is_double' => 'is_float', 'doubleval' => 'floatval', '_' => 'gettext',
    ], 'since' => '8.6', 'severity' => 'deprecated', 'note' => 'deprecated function alias'],
    ['rule' => Rector\Removing\Rector\FuncCall\RemoveFuncCallArgRector::class, 'config' => [new RemoveFuncCallArg('define', 2)], 'since' => '8.6', 'severity' => 'deprecated', 'note' => 'define() $case_insensitive argument is deprecated'],
];
