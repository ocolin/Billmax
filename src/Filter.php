<?php

declare( strict_types = 1 );

namespace Ocolin\Billmax;

use LogicException;

/**
 * Fluent builder for BillMax's `fltrs` query parameter.
 *
 * BillMax filters are strings shaped like `field:operator:value`, with several
 * conditions joined by `&` (meaning AND). Writing those by hand invites typos
 * and escaping mistakes, so this class assembles them from method calls.
 *
 * Example:
 *
 *     Filter::where( 'state' )->in( [0, 2] )
 *           ->also( 'company' )->like( '%widgets%' )
 *           ->build();
 *
 * The result is a plain string. Pass it as the `fltrs` key of the query array
 * and Guzzle URL-encodes it. That is why `build()` uses a literal `&` between
 * conditions and does not encode anything itself.
 *
 * Every condition takes two calls: where()/also() names the field, then an
 * operator method supplies the operator and value. Splitting it that way is
 * what lets the calls read like a sentence.
 */
class Filter
{
    /**
     * @var array<int, array{field: string, operator: string, value: string}>
     *      Completed conditions, in the order they were added. Values are
     *      stored as strings so build() never has to guess at types.
     */
    private array $conditions = [];

    /**
     * @var ?string Field named by where()/also() that is still waiting for an
     *              operator. Null means there is no half-finished condition.
     *              build() and addCondition() use it to catch misuse.
     */
    private ?string $pendingField = null;


    /* WHERE FIELD
    ----------------------------------------------------------------------------- */

    /**
     * Start a new filter by naming the first field.
     *
     * This is a static factory, so callers never write `new Filter()`. That is
     * the whole reason the chain can start with `Filter::where()`.
     *
     * @param string $field Name of the database column to filter on.
     * @return self
     */
    public static function where( string $field ) : self
    {
        $instance = new self();
        $instance->pendingField = $field;

        return $instance;
    }



    /* ALSO ADD A CONDITION
    ----------------------------------------------------------------------------- */

    /**
     * Name the field for the next condition (joined to the previous with AND).
     *
     * This is a separate method from where() because PHP cannot have a static
     * and an instance method with the same name. `also()` also reads better
     * in the middle of a chain.
     *
     * @param string $field Name of the database column to filter on.
     * @return self
     */
    public function also( string $field ) : self
    {
        $this->pendingField = $field;

        return $this;
    }



    /* BUILD QUERY
    ----------------------------------------------------------------------------- */

    /**
     * Assemble all conditions into the string BillMax expects in `fltrs`.
     *
     * @return string Conditions joined by `&`, e.g. `state:in:[0,2]&id:gt:5`.
     * @throws LogicException If a field was named but never given an operator.
     *                        That would silently drop a condition and return
     *                        wrong data, so it fails loudly instead.
     */
    public function build() : string
    {
        if( $this->pendingField !== null ) {
            throw new LogicException(
                message: "Filter field '{$this->pendingField}' has no operator."
            );
        }

        $output = '';

        foreach( $this->conditions as $condition )
        {
            $value = self::escape( value: $condition['value'] );
            $output .= '&' . trim(
                    string: $condition['field']
                    . ':' . $condition['operator']
                    . ':' . $value
                );
        }

        return ltrim( string: $output, characters: '&' );
    }



    /* ADD A CONDITION
    ----------------------------------------------------------------------------- */

    /**
     * Complete the pending field with an operator and value.
     *
     * Every public operator method funnels through here, so the checks and the
     * bookkeeping live in exactly one place.
     *
     * @param string $operator BillMax operator name (eq, like, in, ...).
     * @param string|int|float $value Value to compare against.
     * @return self
     * @throws LogicException If no field was named first with where()/also().
     */
    private function addCondition( string $operator, string|int|float $value ): self
    {
        if( $this->pendingField === null ) {
            throw new LogicException(
                message: "No field set. Call where() or also() before an operator."
            );
        }

        $this->conditions[] = [
            'field'    => $this->pendingField,
            'operator' => $operator,
            'value'    => (string)$value,
        ];
        $this->pendingField = null;

        return $this;
    }



    /* OPERATOR FUNCTIONS
    ----------------------------------------------------------------------------- */

    /**
     * Field equals value.
     *
     * @param string|int|float $value Value to match exactly.
     * @return self
     * @throws LogicException If no field was named first.
     */
    public function eq( string|int|float $value ) : self
    {
        return $this->addCondition( operator: 'eq', value: $value );
    }

    /**
     * Field does not equal value.
     *
     * @param string|int|float $value Value to exclude.
     * @return self
     * @throws LogicException If no field was named first.
     */
    public function ne( string|int|float $value ) : self
    {
        return $this->addCondition( operator: 'ne', value: $value );
    }

    /**
     * Field matches a pattern.
     *
     * The caller supplies the wildcards, e.g. '%widgets%' for "contains" or
     * 'widgets%' for "starts with". This class does not add any, because the
     * caller needs control over where they go.
     *
     * @param string $value Pattern, including any `%` wildcards.
     * @return self
     * @throws LogicException If no field was named first.
     */
    public function like( string $value ) : self
    {
        return $this->addCondition( operator: 'like', value: $value );
    }

    /**
     * Field does not match a pattern. Wildcards work as in like().
     *
     * @param string $value Pattern, including any `%` wildcards.
     * @return self
     * @throws LogicException If no field was named first.
     */
    public function nlike( string $value ) : self
    {
        return $this->addCondition( operator: 'nlike', value: $value );
    }

    /**
     * Field is one of the listed values.
     *
     * The values are joined with commas and wrapped in brackets, the format
     * BillMax expects. Spaces inside the list are significant to the API, so
     * none are added. Note that implode() turns `true` into '1' and `false`
     * into '', so avoid booleans here.
     *
     * @param list<string|int|float|bool> $value Values to match.
     * @return self
     * @throws LogicException If no field was named first.
     */
    public function in( array $value ) : self
    {
        return $this->addCondition(
            operator: 'in',
            value: '[' . implode( separator: ',', array: $value ) . ']'
        );
    }

    /**
     * Field is none of the listed values. Formatting works as in in().
     *
     * @param list<string|int|float|bool> $value Values to exclude.
     * @return self
     * @throws LogicException If no field was named first.
     */
    public function nin( array $value ) : self
    {
        return $this->addCondition(
            operator: 'nin',
            value: '[' . implode( separator: ',', array: $value ) . ']'
        );
    }

    /**
     * Field (a multi-value column) contains all of the listed values.
     *
     * @param list<string|int|float|bool> $value Values it must have.
     * @return self
     * @throws LogicException If no field was named first.
     */
    public function has( array $value ) : self
    {
        return $this->addCondition(
            operator: 'has',
            value: '[' . implode( separator: ',', array: $value ) . ']'
        );
    }

    /**
     * Field (a multi-value column) does not contain the listed values.
     *
     * @param list<string|int|float|bool> $value Values it must not have.
     * @return self
     * @throws LogicException If no field was named first.
     */
    public function nhas( array $value ) : self
    {
        return $this->addCondition(
            operator: 'nhas',
            value: '[' . implode( separator: ',', array: $value ) . ']'
        );
    }

    /**
     * Field is greater than value.
     *
     * @param string|int|float $value Lower bound (exclusive).
     * @return self
     * @throws LogicException If no field was named first.
     */
    public function gt( string|int|float $value ) : self
    {
        return $this->addCondition( operator: 'gt', value: $value );
    }

    /**
     * Field is less than value.
     *
     * @param string|int|float $value Upper bound (exclusive).
     * @return self
     * @throws LogicException If no field was named first.
     */
    public function lt( string|int|float $value ) : self
    {
        return $this->addCondition( operator: 'lt', value: $value );
    }

    /**
     * Field is greater than or equal to value.
     *
     * @param string|int|float $value Lower bound (inclusive).
     * @return self
     * @throws LogicException If no field was named first.
     */
    public function gte( string|int|float $value ) : self
    {
        return $this->addCondition( operator: 'gte', value: $value );
    }

    /**
     * Field is less than or equal to value.
     *
     * @param string|int|float $value Upper bound (inclusive).
     * @return self
     * @throws LogicException If no field was named first.
     */
    public function lte( string|int|float $value ) : self
    {
        return $this->addCondition( operator: 'lte', value: $value );
    }

    /**
     * Full-text search, natural language mode.
     *
     * Only works on a column that has a full-text index in BillMax (the API
     * docs call it `fulltextindex`).
     *
     * @param string $value Words to search for.
     * @return self
     * @throws LogicException If no field was named first.
     */
    public function ft( string $value ) : self
    {
        return $this->addCondition( operator: 'ft', value: $value );
    }

    /**
     * Full-text search, boolean mode (supports operators such as + and -).
     *
     * @param string $value Boolean-mode search expression.
     * @return self
     * @throws LogicException If no field was named first.
     */
    public function ftb( string $value ) : self
    {
        return $this->addCondition( operator: 'ftb', value: $value );
    }

    /**
     * Full-text search with query expansion (also matches related terms).
     *
     * @param string $value Words to search for.
     * @return self
     * @throws LogicException If no field was named first.
     */
    public function ftq( string $value ) : self
    {
        return $this->addCondition( operator: 'ftq', value: $value );
    }



    /* ESCAPE CERTAIN CHARACTERS
    ----------------------------------------------------------------------------- */

    /**
     * Backslash-escape the two characters that have meaning in the filter
     * syntax: `&` (condition separator) and `:` (part separator). Without
     * this, a company named "Time:Warner" or "Widgets&Gadgets" would be read
     * as extra filter parts.
     *
     * @param string $value Value to escape.
     * @return string Escaped value.
     */
    private static function escape( string $value ) : string
    {
        $string = str_replace( search: '&', replace: '\&', subject: $value );

        return str_replace( search: ':', replace: '\:', subject: $string );
    }
}