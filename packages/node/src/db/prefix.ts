import {
  type KyselyPlugin, type PluginTransformQueryArgs, type PluginTransformResultArgs, type QueryResult,
  type RootOperationNode, type UnknownRow, OperationNodeTransformer, type TableNode, IdentifierNode,
} from 'kysely';

class PrefixTransformer extends OperationNodeTransformer {
  constructor(private readonly prefix: string) {
    super();
  }
  protected override transformTable(node: TableNode): TableNode {
    const t = super.transformTable(node);
    const name = t.table.identifier.name;
    if (name.startsWith(this.prefix)) return t;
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
