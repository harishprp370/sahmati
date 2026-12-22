import {
  type KyselyPlugin, type PluginTransformQueryArgs, type PluginTransformResultArgs, type QueryResult,
  type RootOperationNode, type UnknownRow, OperationNodeTransformer, type TableNode, IdentifierNode,
} from 'kysely';

/** Sahmati's own tables (keys of SahmatiDatabase). Anything else, such as an alias, is left alone. */
const TABLES = new Set([
  'purposes', 'notices', 'consents', 'principal_states', 'guardians', 'nominees', 'data_requests', 'holds',
  'processing_logs', 'sharing_logs', 'breaches', 'breach_notifications', 'notice_deliveries', 'markers', 'erasures', 'processor_notifications', 'schema_version',
]);

class PrefixTransformer extends OperationNodeTransformer {
  constructor(private readonly prefix: string) {
    super();
  }
  protected override transformTable(node: TableNode): TableNode {
    const t = super.transformTable(node);
    const name = t.table.identifier.name;
    if (!TABLES.has(name)) return t;   // already prefixed, or an alias ("consents as c" -> c.id)
    return { ...t, table: { ...t.table, identifier: IdentifierNode.create(this.prefix + name) } };
  }
}

/** Adds Sahmati's table prefix ("sahmati_") to every table it queries. */
export class TablePrefixPlugin implements KyselyPlugin {
  private readonly transformer: PrefixTransformer;
  constructor(prefix: string) {
    this.transformer = new PrefixTransformer(prefix);
  }
  transformQuery(args: PluginTransformQueryArgs): RootOperationNode {
    return this.transformer.transformNode(args.node);
  }
  async transformResult(args: PluginTransformResultArgs): Promise<QueryResult<UnknownRow>> {
    return args.result;
  }
}
